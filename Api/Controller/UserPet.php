<?php

namespace Sylphian\UserPets\Api\Controller;

use Sylphian\UserPets\Repository\UserPetsRepository;
use XF\Api\Controller\AbstractController;
use XF\Mvc\ParameterBag;
use XF\Mvc\Reply\AbstractReply;

/**
 * @api-group User pets
 */
class UserPet extends AbstractController
{
	protected function preDispatchController($action, ParameterBag $params): void
	{
		$this->assertApiScopeByRequestMethod('sylphian_userpets');
	}

	/**
	 * @api-desc Gets the pet of the specified user.
	 *
	 * @api-out UserPets $pet
	 */
	public function actionGet(ParameterBag $params): AbstractReply
	{
		$userId = (int) $params->user_id;

		/** @var UserPetsRepository $petsRepo */
		$petsRepo = $this->repository(UserPetsRepository::class);
		$pet = $petsRepo->getVisiblePets([$userId])[$userId] ?? null;
		if (!$pet)
		{
			return $this->notFound(\XF::phrase('sylphian_userpets_pet_not_found'));
		}

		return $this->apiResult(['pet' => $pet->toApiResult()]);
	}
}
