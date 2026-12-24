<?php

namespace Sylphian\UserPets\Repository;

use Sylphian\Library\Logger\Logger;
use Sylphian\UserPets\Entity\UserPets;
use Sylphian\UserPets\Helper\UserPetOptOut;
use Sylphian\UserPets\Service\PetLeveling;
use XF\Db\DuplicateKeyException;
use XF\Entity\User;
use XF\Mvc\Entity\Repository;
use XF\PrintableException;
use XF\Repository\UserAlertRepository;

class UserPetsRepository extends Repository
{
	/**
	 * Get a user's pet
	 *
	 * @param int $userId The user ID
	 * @return UserPets|null The pet entity or null if not found
	 */
	public function getUserPet(int $userId): ?UserPets
	{
		/** @var UserPets|null $pet */
		$pet = $this->finder('Sylphian\UserPets:UserPets')
			->where('user_id', $userId)
			->fetchOne();

		return $pet;
	}

	/**
	 * Gets the pets other people may see. Users who turned their pet off, were deleted or have no pet are
	 * left out.
	 *
	 * @param list<int> $userIds
	 * @return array<int, UserPets> user ID => pet
	 */
	public function getVisiblePets(array $userIds): array
	{
		if (!$userIds)
		{
			return [];
		}

		$pets = $this->finder('Sylphian\UserPets:UserPets')
			->with('User', true)
			->with('User.Profile')
			->where('user_id', $userIds)
			->order('user_id')
			->fetch();

		$visible = [];
		/** @var UserPets $pet */
		foreach ($pets AS $pet)
		{
			if (!UserPetOptOut::isDisabledForUser($pet->User))
			{
				$visible[$pet->user_id] = $pet;
			}
		}

		return $visible;
	}

	/**
	 * Create a new pet for a user
	 *
	 * @param int $userId The user ID
	 * @return UserPets The newly created pet
	 */
	public function createPet(int $userId): UserPets
	{
		/** @var UserPets $pet */
		$pet = $this->em->create('Sylphian\UserPets:UserPets');
		$pet->user_id = $userId;
		$pet->level = 1;
		$pet->experience = 0;
		$pet->hunger = 100;
		$pet->sleepiness = 100;
		$pet->happiness = 100;
		$pet->state = 'idle';
		$pet->last_update = \XF::$time;
		$pet->last_action_time = 0;
		$pet->last_duel_time = 0;
		$pet->created_at = \XF::$time;

		try
		{
			$pet->save();
		}
		catch (DuplicateKeyException $e)
		{
			// Another request created this user's pet first, so use that one.
			return $this->getUserPet($userId) ?? $pet;
		}
		catch (\Exception $e)
		{
			Logger::error(
				"Failed to create pet for user_id {$userId}.",
				['error' => $e->getMessage()]
			);
		}

		return $pet;
	}

	/**
	 * Get a user's pet, creating one if it does not exist yet.
	 *
	 * @param int $userId The user ID
	 * @return UserPets The existing or newly created pet
	 */
	public function getOrCreatePet(int $userId): UserPets
	{
		return $this->getUserPet($userId) ?? $this->createPet($userId);
	}

	/**
	 * Get available sprite sheet options
	 *
	 * @return array List of available sprite sheets as field_choices array
	 */
	public function getAvailableSpriteSheets(): array
	{
		$rootDir = \XF::getRootDirectory();
		$spritesheetDir = $rootDir . '/data/assets/sylphian/userpets/spritesheets';

		$options = [];

		if (is_dir($spritesheetDir))
		{
			$files = array_diff(scandir($spritesheetDir), ['.', '..']);
			foreach ($files AS $file)
			{
				if (preg_match('/.png$/i', $file))
				{
					$identifier = strtolower(preg_replace('/[^a-z0-9_]/i', '_', pathinfo($file, PATHINFO_FILENAME)));

					$displayLabel = ucwords(str_replace('_', ' ', pathinfo($file, PATHINFO_FILENAME)));

					if (!isset($options[$identifier]))
					{
						$options[$identifier] = $displayLabel;
					}
					else
					{
						$count = 1;
						while (isset($options["{$identifier}_{$count}"]))
						{
							$count++;
						}
						$options["{$identifier}_{$count}"] = $displayLabel . " {$count}";
					}
				}
			}
		}
		else
		{
			Logger::error('Spritesheet directory not found', [
				'spritesheetDir' => $spritesheetDir,
			]);
		}

		if (empty($options))
		{
			$options['empty'] = 'Add a spritesheet here to act as a fallback if a user does not select a pet.';
		}

		return $options;
	}

	/**
	 * Keeps the pet with the most experience and folds the others into it: their duels move to the kept
	 * pet and they are deleted. Open duels between the pets are declined first, as they would become a
	 * duel against itself.
	 *
	 * @param list<int> $petIds
	 * @return int|null the kept pet ID, or null if none of the pets exist
	 */
	public function mergePets(array $petIds): ?int
	{
		if (!$petIds)
		{
			return null;
		}

		$db = $this->db();
		$ids = array_map('intval', $db->fetchAllColumn(
			'SELECT pet_id FROM xf_user_pets WHERE pet_id IN (' . $db->quote($petIds) . ') ORDER BY experience DESC, pet_id'
		));
		$keep = array_shift($ids);
		if (!$ids)
		{
			return $keep;
		}

		$quotedAll = $db->quote(array_merge([$keep], $ids));
		$selfDuels = $db->fetchPairs("
			SELECT duel_id, status
			FROM xf_user_pets_duels
			WHERE status IN ('pending', 'accepted')
				AND challenger_pet_id IN ({$quotedAll})
				AND opponent_pet_id IN ({$quotedAll})
		");

		/** @var UserPetsDuelRepository $duelRepo */
		$duelRepo = $this->repository('Sylphian\UserPets:UserPetsDuel');
		foreach ($selfDuels AS $duelId => $status)
		{
			$duelRepo->transitionStatus((int) $duelId, $status, 'declined');
		}

		$quotedDropped = $db->quote($ids);
		foreach (['challenger_pet_id', 'opponent_pet_id', 'winner_pet_id', 'loser_pet_id'] AS $col)
		{
			$db->update('xf_user_pets_duels', [$col => $keep], "{$col} IN ({$quotedDropped})");
		}
		$db->delete('xf_user_pets', "pet_id IN ({$quotedDropped})");

		return $keep;
	}

	/**
	 * Award experience to a user's pet
	 *
	 * @param int $userId The user ID to award experience to
	 * @param int $amountOfExp The amount of experience to award
	 * @param bool $updateActionTime Whether to update the last_action_time field
	 */
	public function awardPetExperience(int $userId, int $amountOfExp, bool $updateActionTime = true): void
	{
		if ($amountOfExp <= 0)
		{
			return;
		}

		if (UserPetOptOut::isDisabledByUserId($userId))
		{
			return;
		}

		$app = \XF::app();

		$pet = $this->getOrCreatePet($userId);

		$petLevelingService = new PetLeveling();
		$oldLevel = $pet->level;
		$leveledUp = $petLevelingService->addExperience($pet, $amountOfExp);

		if ($updateActionTime)
		{
			$pet->last_action_time = \XF::$time;
		}

		try
		{
			$pet->save();

			if ($leveledUp)
			{
				/** @var UserAlertRepository $alertRepo */
				$alertRepo = $app->repository('XF:UserAlert');

				/** @var User $user */
				$user = $app->em()->find('XF:User', $userId);

				if ($user)
				{
					$alertRepo->alertFromUser(
						$user,
						$user,
						'syl_userpet',
						$pet->pet_id,
						'levelup',
						[
							'old_level' => $oldLevel,
							'new_level' => $pet->level,
							'exp_amount' => $amountOfExp,
						],
						['autoRead' => true]
					);
				}
			}
		}
		catch (PrintableException|\Exception $e)
		{
			Logger::error('Could not award pet exp: ' . $e->getMessage(), [
				'exception' => $e->getMessage(),
				'trace' => $e->getTrace(),
			]);
		}
	}
}
