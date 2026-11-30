<?php

namespace Sylphian\UserPets\Listener;

use Sylphian\UserPets\Repository\UserPetsDuelRepository;
use XF\Service\User\DeleteCleanUpService;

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
}
