<?php

namespace Sylphian\UserPets\Pub\Controller;

use Sylphian\Library\Logger\Logger;
use Sylphian\UserPets\Entity\UserPets;
use Sylphian\UserPets\Entity\UserPetsDuel;
use Sylphian\UserPets\Service\DuelChallengeResult;
use XF\Mvc\ParameterBag;
use XF\Mvc\Reply\Error;
use XF\Mvc\Reply\Exception;
use XF\Mvc\Reply\Redirect;
use XF\Mvc\Reply\View;
use XF\Phrase;
use XF\Pub\Controller\AbstractController;

class UserPetDuel extends AbstractController
{
	/**
	 * @throws Exception
	 */
	protected function preDispatchController($action, ParameterBag $params): void
	{
		parent::preDispatchController($action, $params);

		if (!\XF::options()->sylphian_userpets_duel_enable)
		{
			throw $this->exception($this->noPermission());
		}
	}

	/**
	 * @param ParameterBag $params The route parameters
	 * @return View|Error The view
	 */
	public function actionChallenge(ParameterBag $params): View|Error
	{
		$opponentPetId = $this->filter('opponent_pet_id', 'uint');

		if (!$opponentPetId && isset($params['opponent_pet_id']))
		{
			$opponentPetId = $params['opponent_pet_id'];
		}

		if (!$opponentPetId)
		{
			return $this->error(\XF::phrase('sylphian_userpets_invalid_opponent'));
		}

		$visitor = \XF::visitor();
		/** @var UserPets $myPet */
		$myPet = $this->finder('Sylphian\UserPets:UserPets')
			->where('user_id', $visitor->user_id)
			->fetchOne();

		if (!$myPet)
		{
			return $this->error(\XF::phrase('sylphian_userpets_you_dont_have_pet'));
		}

		/** @var UserPets $opponentPet */
		$opponentPet = $this->em()->find('Sylphian\UserPets:UserPets', $opponentPetId);
		if (!$opponentPet)
		{
			return $this->error(\XF::phrase('sylphian_userpets_invalid_opponent'));
		}

		Logger::debug('Duel Challenge', [
			'myPet' => $myPet->toArray(),
			'opponentPet' => $opponentPet->toArray(),
		]);

		return $this->view('Sylphian\UserPets:DuelChallenge', 'sylphian_userpets_duel_challenge', [
			'myPet' => $myPet,
			'opponentPet' => $opponentPet,
		]);
	}

	/**
	 * Process the duel challenge confirmation
	 *
	 * @return Redirect|Error
	 * @throws Exception
	 */
	public function actionChallengeConfirm(): Redirect|Error
	{
		$this->assertPostOnly();

		$opponentPetId = $this->filter('opponent_pet_id', 'uint');
		$myPetId = $this->filter('my_pet_id', 'uint');

		Logger::debug("Duel challenge confirmation received for pets: {$myPetId} vs {$opponentPetId}");

		if (!$opponentPetId || !$myPetId)
		{
			return $this->error(\XF::phrase('sylphian_userpets_invalid_pet_data'));
		}

		/** @var UserPets $myPet */
		$myPet = $this->em()->find('Sylphian\UserPets:UserPets', $myPetId);

		/** @var UserPets $opponentPet */
		$opponentPet = $this->em()->find('Sylphian\UserPets:UserPets', $opponentPetId);

		if (!$myPet || !$opponentPet)
		{
			return $this->error(\XF::phrase('sylphian_userpets_invalid_pet_data'));
		}

		$visitor = \XF::visitor();
		if ($myPet->user_id !== $visitor->user_id)
		{
			return $this->error(\XF::phrase('sylphian_userpets_not_your_pet'));
		}

		/** @var \Sylphian\UserPets\Service\UserPetDuel $duelService */
		$duelService = $this->service('Sylphian\UserPets:UserPetDuel');
		$result = $duelService->createDuelChallenge($myPetId, $opponentPetId);

		if (!$result->isSuccess())
		{
			return match ($result->getStatus())
			{
				DuelChallengeResult::ERROR_DUEL_ALREADY_EXISTS => Logger::loggedWarning(
					\XF::phrase('sylphian_userpets_challenge_already_pending'),
					['result' => $result->getStatus()]
				),
				DuelChallengeResult::ERROR_SAME_PET => Logger::loggedWarning(
					\XF::phrase('sylphian_userpets_cannot_challenge_self'),
					['result' => $result->getStatus()]
				),
				DuelChallengeResult::ERROR_ON_COOLDOWN => Logger::loggedWarning(
					\XF::phrase('sylphian_userpets_duel_on_cooldown', [
						'remaining_time' => $this->formatRemainingTime($result->getData()['remaining_time']),
					]),
					['result' => $result->getStatus()]
				),
				DuelChallengeResult::ERROR_USER_DISABLED => Logger::loggedWarning(
					\XF::phrase('sylphian_userpets_disabled_pet'),
					['result' => $result->getStatus()]
				),
				default => Logger::loggedWarning(
					\XF::phrase('sylphian_userpets_challenge_failed'),
					['result' => $result->getStatus()]
				),
			};
		}

		return $this->redirect(
			$this->buildLink('index'),
			\XF::phrase('sylphian_userpets_challenge_sent_successfully')
		);
	}

	/**
	 * Accept a duel challenge
	 *
	 * @return View|Redirect|Error
	 */
	public function actionAcceptChallenge(): Redirect|View|Error
	{
		$duelId = $this->filter('duel_id', 'uint');

		if (!$duelId)
		{
			return $this->error(\XF::phrase('sylphian_userpets_invalid_duel'));
		}

		if (!$this->isPost())
		{
			return $this->respondView($duelId, true);
		}

		$visitor = \XF::visitor();

		/** @var \Sylphian\UserPets\Service\UserPetDuel $duelService */
		$duelService = $this->service('Sylphian\UserPets:UserPetDuel');
		$result = $duelService->acceptChallenge($duelId, $visitor->user_id);

		if (!$result->isSuccess())
		{
			return $this->error(\XF::phrase('sylphian_userpets_duel_accept_failed', [
				'error' => $result->getData()['error'] ?? \XF::phrase('sylphian_userpets_duel_error_unknown'),
			]));
		}

		return $this->redirect(
			$this->buildLink('account/alerts'),
			\XF::phrase('sylphian_userpets_duel_accepted_successfully')
		);
	}

	/**
	 * Reject a duel challenge
	 *
	 * @return View|Redirect|Error
	 */
	public function actionRejectChallenge(): Redirect|View|Error
	{
		$duelId = $this->filter('duel_id', 'uint');

		if (!$duelId)
		{
			return $this->error(\XF::phrase('sylphian_userpets_invalid_duel'));
		}

		if (!$this->isPost())
		{
			return $this->respondView($duelId, false);
		}

		$visitor = \XF::visitor();

		/** @var \Sylphian\UserPets\Service\UserPetDuel $duelService */
		$duelService = $this->service('Sylphian\UserPets:UserPetDuel');
		$result = $duelService->rejectChallenge($duelId, $visitor->user_id);

		if (!$result->isSuccess())
		{
			return $this->error(\XF::phrase('sylphian_userpets_duel_reject_failed', [
				'error' => $result->getData()['error'] ?? \XF::phrase('sylphian_userpets_duel_error_unknown'),
			]));
		}

		return $this->redirect(
			$this->buildLink('account/alerts'),
			\XF::phrase('sylphian_userpets_duel_rejected_successfully')
		);
	}

	/**
	 * Accept and decline change state, so a plain link only shows this confirmation and the form posts with a CSRF token.
	 */
	private function respondView(int $duelId, bool $accept): View|Error
	{
		/** @var UserPetsDuel|null $duel */
		$duel = $this->em()->find('Sylphian\UserPets:UserPetsDuel', $duelId);
		if (!$duel)
		{
			return $this->error(\XF::phrase('sylphian_userpets_duel_error_not_found'));
		}

		return $this->view('Sylphian\UserPets:DuelRespond', 'sylphian_userpets_duel_respond', [
			'duel' => $duel,
			'accept' => $accept,
		]);
	}

	/**
	 * Rounds up to whole minutes, so a wait of under a minute never renders as an empty string.
	 */
	private function formatRemainingTime(int $seconds): Phrase
	{
		$totalMinutes = max(1, (int) ceil($seconds / 60));
		$hours = intdiv($totalMinutes, 60);
		$minutes = $totalMinutes % 60;

		if ($hours && $minutes)
		{
			return \XF::phrase('x_hours_y_minutes', ['hours' => $hours, 'minutes' => $minutes]);
		}

		if ($hours)
		{
			return \XF::phrase('x_hours', ['count' => $hours]);
		}

		return \XF::phrase('x_minutes', ['count' => $minutes]);
	}
}
