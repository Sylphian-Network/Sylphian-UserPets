<?php

namespace Sylphian\UserPets\Api\Controller;

use Sylphian\UserPets\Entity\UserPets as UserPetsEntity;
use Sylphian\UserPets\Repository\UserPetsRepository;
use Sylphian\UserPets\Repository\UserPetsSpritesheetRepository;
use XF\Api\Controller\AbstractController;
use XF\Mvc\Entity\Entity;
use XF\Mvc\ParameterBag;
use XF\Mvc\Reply\AbstractReply;

/**
 * @api-group User pets
 */
class UserPets extends AbstractController
{
	protected const int MAX_USERS = 100;

	protected function preDispatchController($action, ParameterBag $params): void
	{
		$this->assertApiScopeByRequestMethod('sylphian_userpets');
	}

	/**
	 * @api-desc Gets the pets of several users. Users without a visible pet are left out.
	 *
	 * @api-in <req> int[] $user_ids
	 *
	 * @api-out UserPets[] $pets Pets keyed by user ID
	 */
	public function actionGet(): AbstractReply
	{
		$userIds = $this->filter('user_ids', 'array-uint');
		if (!$userIds)
		{
			return $this->requiredInputMissing('user_ids');
		}

		$userIds = array_unique(array_filter($userIds));
		if (count($userIds) > self::MAX_USERS)
		{
			return $this->apiError(
				\XF::phrase('sylphian_userpets_api_too_many_user_ids', ['max' => self::MAX_USERS]),
				'too_many_user_ids',
				['max' => self::MAX_USERS]
			);
		}

		/** @var UserPetsRepository $petsRepo */
		$petsRepo = $this->repository(UserPetsRepository::class);
		/** @var UserPetsSpritesheetRepository $spritesheetRepo */
		$spritesheetRepo = $this->repository(UserPetsSpritesheetRepository::class);

		$options = ['sprite_choice_map' => $spritesheetRepo->getChoiceMap()];
		$pets = array_map(
			fn (UserPetsEntity $pet) => $pet->toApiResult(Entity::VERBOSITY_NORMAL, $options),
			$petsRepo->getVisiblePets($userIds)
		);

		// An empty array would be sent as a JSON list, while any other result is a JSON object.
		return $this->apiResult(['pets' => $pets ?: new \stdClass()]);
	}
}
