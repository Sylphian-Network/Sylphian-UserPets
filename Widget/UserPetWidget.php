<?php

namespace Sylphian\UserPets\Widget;

use Sylphian\Library\Logger\Logger;
use Sylphian\UserPets\Helper\UserPetOptOut;
use Sylphian\UserPets\Repository\UserPetsRepository;
use Sylphian\UserPets\Repository\UserPetsSpritesheetRepository;
use Sylphian\UserPets\Repository\UserPetsTutorialRepository;
use Sylphian\UserPets\Service\PetLeveling;
use Sylphian\UserPets\Service\PetManager;
use XF\Entity\User;
use XF\Entity\Widget;
use XF\PrintableException;
use XF\Widget\AbstractWidget;
use XF\Widget\WidgetRenderer;

class UserPetWidget extends AbstractWidget
{
	public function render(?Widget $widget = null): ?WidgetRenderer
	{
		$visitor = \XF::visitor();
		if (!$visitor->user_id)
		{
			return null; // Guests can't have pets
		}

		/** @var UserPetsSpritesheetRepository $ssRepo */
		$ssRepo = $this->repository(UserPetsSpritesheetRepository::class);

		$profileViewing = $this->contextParams['user']['user_id'] ?? null;

		if ($profileViewing === null || $profileViewing === $visitor->user_id)
		{
			// Viewing own pet
			if (UserPetOptOut::isDisabledForUser($visitor))
			{
				return null;
			}

			$repo = $this->repository(UserPetsRepository::class);
			$pet = $repo->getOrCreatePet($visitor->user_id);

			$renderConfig = $ssRepo->getRenderConfigForUser($visitor);

			$actionUrl = $this->app()->router()->buildLink('userPets/actions');
			$petManager = new PetManager($pet);
			try
			{
				$petManager->updateStats();
			}
			catch (PrintableException $e)
			{
				Logger::error(
					'Failed to update pet stats for user_id ' . $visitor->user_id,
					['error' => $e->getMessage(), 'trace' => $e->getTrace()]
				);
			}

			$petLeveling = new PetLeveling();
			$levelProgress = $petLeveling->getLevelProgressPercentage($pet);
			$expNeeded = $petLeveling->getExperienceNeededToLevelUp($pet);

			$tutorials = [];
			$allCompleted = true;
			if (\XF::options()->sylphian_userpets_enable_tutorial)
			{
				/** @var UserPetsTutorialRepository $tutorialRepo */
				$tutorialRepo = $this->repository('Sylphian\\UserPets:UserPetsTutorial');
				$tutorials = $tutorialRepo->getUserTutorials($visitor->user_id);
				foreach ($tutorials AS $t)
				{
					if (!$t['completed'])
					{
						$allCompleted = false;
						break;
					}
				}
				if ($allCompleted && !empty($tutorials))
				{
					$tutorials = [];
				}
			}

			return $this->renderer('sylphian_userpets_own_widget', [
				'widget'        => $widget,
				'pet'           => $pet,
				'customPetName' => $pet->custom_name,
				'actionUrl'     => $actionUrl,
				'levelProgress' => $levelProgress,
				'expNeeded'     => $expNeeded,
				'petRender'     => $renderConfig,
				'tutorial'      => $tutorials,
				'scaleMin'      => \XF::options()->sylphian_userpets_scale_min ?? 0.5,
				'scaleMax'      => \XF::options()->sylphian_userpets_scale_max ?? 1.0,
			]);
		}
		else
		{
			// Viewing someone else's profile
			/** @var UserPetsRepository $repo */
			$repo = $this->repository('Sylphian\\UserPets:UserPets');
			$pet = $repo->getUserPet($profileViewing);
			if (!$pet)
			{
				return null;
			}

			/** @var User $profileUser */
			$profileUser = $this->em()->find('XF:User', $profileViewing);

			if (UserPetOptOut::isDisabledForUser($profileUser))
			{
				return null;
			}

			$renderConfig = $ssRepo->getRenderConfigForUser($profileUser);

			$petManager = new PetManager($pet);
			try
			{
				$petManager->updateStats();
			}
			catch (PrintableException $e)
			{
				Logger::error(
					'Failed to update pet stats for user_id ' . $profileViewing,
					['error' => $e->getMessage(), 'trace' => $e->getTrace()]
				);
			}

			$petLeveling = new PetLeveling();
			$levelProgress = $petLeveling->getLevelProgressPercentage($pet);
			$expNeeded = $petLeveling->getExperienceNeededToLevelUp($pet);

			return $this->renderer('sylphian_userpets_other_widget', [
				'widget'        => $widget,
				'pet'           => $pet,
				'custom_pet_name' => $pet->custom_name,
				'levelProgress' => $levelProgress,
				'expNeeded'     => $expNeeded,
				'petRender'     => $renderConfig,
				'scaleMin'      => \XF::options()->sylphian_userpets_scale_min ?? 0.5,
				'scaleMax'      => \XF::options()->sylphian_userpets_scale_max ?? 1.0,
			]);
		}
	}
}
