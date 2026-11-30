<?php

namespace Sylphian\UserPets\Repository;

use Sylphian\Library\Logger\Logger;
use Sylphian\UserPets\Entity\UserPetsDuel;
use Sylphian\UserPets\Helper\UserPetOptOut;
use XF\Entity\User;
use XF\Mvc\Entity\Repository;
use XF\PrintableException;
use XF\Repository\UserAlertRepository;

class UserPetsDuelRepository extends Repository
{
	/**
	 * Count completed duel wins for a user (based on their pets winning).
	 */
	public function getUserDuelWins(int $userId): int
	{
		return $this->finder('Sylphian\UserPets:UserPetsDuel')
			->where('status', 'completed')
			->where('winner_pet_id', '>', 0)
			->where('WinnerPet.user_id', $userId)
			->total();
	}

	/**
	 * Count completed duel losses for a user (based on their pets losing).
	 */
	public function getUserDuelLosses(int $userId): int
	{
		return $this->finder('Sylphian\UserPets:UserPetsDuel')
			->where('status', 'completed')
			->where('loser_pet_id', '>', 0)
			->where('LoserPet.user_id', $userId)
			->total();
	}

	/**
	 * Convenience method that returns [wins, losses] for a user.
	 */
	public function getUserWinLossStats(int $userId): array
	{
		$wins = $this->getUserDuelWins($userId);
		$losses = $this->getUserDuelLosses($userId);
		return ['wins' => $wins, 'losses' => $losses];
	}

	/**
	 * Top N users by wins (with losses), used by leaderboard.
	 * Returns an ordered array of rows: [ ['user_id' => int, 'wins' => int, 'losses' => int], ... ]
	 */
	public function getTopUsersByWins(int $limit): array
	{
		$limit = max(0, $limit);
		if ($limit === 0)
		{
			return [];
		}

		$em = $this->em;
		$duelTable = $em->getEntityStructure('Sylphian\UserPets:UserPetsDuel')->table;
		$petsTable = $em->getEntityStructure('Sylphian\UserPets:UserPets')->table;
		$db = $this->db();

		$sql = "
			SELECT t.user_id,
			       SUM(t.wins)   AS wins,
			       SUM(t.losses) AS losses
			FROM (
				SELECT p.user_id, 1 AS wins, 0 AS losses
				FROM {$duelTable} d
				INNER JOIN {$petsTable} p ON p.pet_id = d.winner_pet_id
				WHERE d.status = 'completed'

				UNION ALL

				SELECT p.user_id, 0 AS wins, 1 AS losses
				FROM {$duelTable} d
				INNER JOIN {$petsTable} p ON p.pet_id = d.loser_pet_id
				WHERE d.status = 'completed'
			) AS t
			INNER JOIN xf_user AS u ON (u.user_id = t.user_id)
			GROUP BY t.user_id
			HAVING SUM(t.wins) > 0
			ORDER BY wins DESC, t.user_id
			LIMIT {$limit}
		";

		return $db->fetchAll($sql);
	}

	/**
	 * Replaces the inline pending-duel lookup in the service.
	 */
	public function findExistingPendingDuelBetweenPets(int $petAId, int $petBId): ?UserPetsDuel
	{
		/** @var UserPetsDuel|null */
		return $this->finder('Sylphian\UserPets:UserPetsDuel')
			->whereOr(
				[['challenger_pet_id', $petAId], ['opponent_pet_id', $petBId]],
				[['challenger_pet_id', $petBId], ['opponent_pet_id', $petAId]]
			)
			->where('status', 'pending')
			->fetchOne();
	}

	/**
	 * Create a new duel challenge
	 *
	 * @param int $challengerPetId The challenger pet ID
	 * @param int $opponentPetId The opponent pet ID
	 * @return UserPetsDuel The created duel entity
	 * @throws PrintableException If the duel could not be created
	 */
	public function createDuelChallenge(int $challengerPetId, int $opponentPetId): UserPetsDuel
	{
		/** @var UserPetsDuel $duel */
		$duel = $this->em->create('Sylphian\UserPets:UserPetsDuel');
		$duel->challenger_pet_id = $challengerPetId;
		$duel->opponent_pet_id = $opponentPetId;
		$duel->status = 'pending';
		$duel->created_at = \XF::$time;
		$duel->save();

		return $duel;
	}

	/**
	 * Moves a duel from one status to another only if it is still in the expected status.
	 *
	 * @param array<string, mixed> $extra other columns to write in the same update
	 * @return bool false if the duel was missing or another request moved it first
	 */
	public function transitionStatus(int $duelId, string $from, string $to, array $extra = []): bool
	{
		return $this->db()->update(
			'xf_user_pets_duels',
			['status' => $to] + $extra,
			'duel_id = ? AND status = ?',
			[$duelId, $from]
		) === 1;
	}

	/**
	 * Declines every pending or accepted duel the pets are in. A queued result job then finds the duel
	 * declined and does nothing.
	 *
	 * @param list<int> $petIds
	 */
	public function declineOpenDuels(array $petIds): void
	{
		if (!$petIds)
		{
			return;
		}

		$db = $this->db();
		$quoted = $db->quote($petIds);
		$duels = $db->fetchPairs("
			SELECT duel_id, status
			FROM xf_user_pets_duels
			WHERE status IN ('pending', 'accepted')
				AND (challenger_pet_id IN ({$quoted}) OR opponent_pet_id IN ({$quoted}))
		");

		foreach ($duels AS $duelId => $status)
		{
			$this->transitionStatus((int) $duelId, $status, 'declined');
		}
	}

	/**
	 * Send a duel challenge alert to a user
	 *
	 * @param UserPetsDuel $duel The duel entity
	 * @return bool True if the alert was sent, false otherwise
	 */
	public function sendDuelChallengeAlert(UserPetsDuel $duel): bool
	{
		try
		{
			$app = \XF::app();

			$challengerPet = $duel->ChallengerPet;
			$opponentPet = $duel->OpponentPet;

			if (!$challengerPet || !$opponentPet)
			{
				return false;
			}

			/** @var User $challengerUser */
			$challengerUser = $app->em()->find('XF:User', $challengerPet->user_id);

			/** @var User $opponentUser */
			$opponentUser = $app->em()->find('XF:User', $opponentPet->user_id);

			if (!$challengerUser || !$opponentUser)
			{
				return false;
			}

			/** @var UserAlertRepository $alertRepo */
			$alertRepo = $app->repository('XF:UserAlert');

			if (!UserPetOptOut::isDisabledByUserId($opponentUser->user_id) && !UserPetOptOut::isDisabledByUserId($challengerUser->user_id))
			{
				$alertRepo->alertFromUser(
					$opponentUser,
					$challengerUser,
					'syl_userpet',
					$opponentPet->pet_id,
					'duel_challenge',
					[
						'challenger_name' => $challengerPet->User->username,
						'duel_id' => $duel->duel_id,
					]
				);
			}

			return true;
		}
		catch (\Exception $e)
		{
			Logger::error('Failed to send duel challenge alert', [
				'exception' => $e->getMessage(),
				'duel_id' => $duel->duel_id,
			]);

			return false;
		}
	}
}
