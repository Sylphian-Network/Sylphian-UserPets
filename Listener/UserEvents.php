<?php

namespace Sylphian\UserPets\Listener;

use Sylphian\UserPets\Repository\UserPetsDuelRepository;
use Sylphian\UserPets\Repository\UserPetsRepository;
use XF\Entity\User;
use XF\Service\User\DeleteCleanUpService;
use XF\Service\User\MergeService;

class UserEvents
{
	public static function userDeleteCleanInit(DeleteCleanUpService $deleteService, array &$deletes): void
	{
		$deletes['xf_user_pets_tutorials'] = 'user_id = ?';
	}

	/**
	 * Completed duels are kept so opponents keep their win history.
	 */
	public static function userDeleteCleanSteps(array &$steps, DeleteCleanUpService $deleteCleanUp): void
	{
		$steps[] = static function () use ($deleteCleanUp)
		{
			$userId = $deleteCleanUp->getUserId();
			if (!$userId)
			{
				return null;
			}

			$db = \XF::db();
			$petIds = array_map('intval', $db->fetchAllColumn('SELECT pet_id FROM xf_user_pets WHERE user_id = ?', $userId));
			if (!$petIds)
			{
				return null;
			}

			/** @var UserPetsDuelRepository $duelRepo */
			$duelRepo = \XF::repository('Sylphian\UserPets:UserPetsDuel');
			$duelRepo->declineOpenDuels($petIds);

			$db->delete('xf_user_pets', 'pet_id IN (' . $db->quote($petIds) . ')');

			return null;
		};
	}

	/**
	 * Runs before the source user is deleted, so the delete clean-up then finds nothing of theirs left.
	 */
	public static function userMergeCombine(User $target, User $source, MergeService $mergeService): void
	{
		$db = \XF::db();

		$petIds = $db->fetchAllColumn(
			'SELECT pet_id FROM xf_user_pets WHERE user_id IN (?, ?)',
			[$target->user_id, $source->user_id]
		);

		/** @var UserPetsRepository $petRepo */
		$petRepo = \XF::repository('Sylphian\UserPets:UserPets');
		$keptPetId = $petRepo->mergePets(array_map('intval', $petIds));
		if ($keptPetId)
		{
			$db->update('xf_user_pets', ['user_id' => $target->user_id], 'pet_id = ?', $keptPetId);
		}

		// The unique key skips tutorials the target already has, so the target's own progress wins.
		$db->query(
			'UPDATE IGNORE xf_user_pets_tutorials SET user_id = ? WHERE user_id = ?',
			[$target->user_id, $source->user_id]
		);
		$db->delete('xf_user_pets_tutorials', 'user_id = ?', $source->user_id);
	}
}
