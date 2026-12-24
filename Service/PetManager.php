<?php

namespace Sylphian\UserPets\Service;

use Sylphian\UserPets\Entity\UserPets;
use Sylphian\UserPets\Repository\UserPetsRepository;
use Sylphian\UserPets\Stats\Happiness;
use Sylphian\UserPets\Stats\Hunger;
use Sylphian\UserPets\Stats\Sleepiness;
use XF\PrintableException;

/**
 * Manages a user's pet, including stat updates, actions, and state determination.
 */
class PetManager
{
	/**
	 * The pet entity being managed.
	 *
	 * @var UserPets
	 */
	protected UserPets $pet;

	/**
	 * Array of stat objects keyed by stat name (e.g., 'hunger', 'sleepiness', 'happiness').
	 *
	 * @var array<string, Hunger|Sleepiness|Happiness>
	 */
	protected array $stats = [];


	/**
	 * Map of action names to callable functions that perform them.
	 *
	 * @var array<string, callable>
	 */
	protected array $actionMap = [];

	/**
	 * Constructor.
	 *
	 * Initializes stats and sets up the action map for the pet.
	 *
	 * @param UserPets $pet The pet entity to manage
	 */
	public function __construct(UserPets $pet)
	{
		$this->pet = $pet;

		$this->stats = [
			'hunger' => new Hunger(
				$pet->hunger,
				\XF::options()->sylphian_userpets_hunger_decay,
				\XF::options()->sylphian_userpets_hunger_critical_threshold
			),
			'sleepiness' => new Sleepiness(
				$pet->sleepiness,
				\XF::options()->sylphian_userpets_sleepiness_decay,
				\XF::options()->sylphian_userpets_sleepiness_critical_threshold
			),
			'happiness' => new Happiness(
				$pet->happiness,
				\XF::options()->sylphian_userpets_happiness_decay,
				\XF::options()->sylphian_userpets_happiness_critical_threshold
			),
		];

		$this->actionMap = [
			'feed' => fn () => $this->stats['hunger']->feed(),
			'sleep' => fn () => $this->stats['sleepiness']->sleep(),
			'play' => fn () => $this->stats['happiness']->play($this->stats['hunger']),
		];
	}

	/**
	 * Updates all pet stats based on the elapsed time.
	 *
	 * Stats are only updated if the elapsed time exceeds the configured update interval.
	 * After updating, the pet's state is determined and the entity is saved.
	 *
	 * @throws PrintableException If saving the pet fails
	 */
	public function updateStats(): void
	{
		$current = $this->getCurrentStats();
		if ($current['last_update'] === $this->pet->last_update)
		{
			return;
		}

		foreach ($this->stats AS $key => $stat)
		{
			$stat->setValue($current[$key]);
		}

		$this->pet->bulkSet($current);
		$this->pet->save();
	}

	/**
	 * Works out the pet's stats as of now, without changing or saving the pet.
	 *
	 * @return array{hunger: int, sleepiness: int, happiness: int, state: string, last_update: int}
	 */
	public function getCurrentStats(): array
	{
		$elapsed = intdiv(\XF::$time - $this->pet->last_update, 60);
		$interval = max(1, (int) \XF::options()->sylphian_userpets_stat_update_interval);

		if ($elapsed < $interval)
		{
			return [
				'hunger' => $this->pet->hunger,
				'sleepiness' => $this->pet->sleepiness,
				'happiness' => $this->pet->happiness,
				'state' => $this->pet->state,
				'last_update' => $this->pet->last_update,
			];
		}

		$intervals = intdiv($elapsed, $interval);

		$stats = [];
		foreach ($this->stats AS $key => $stat)
		{
			$stats[$key] = clone $stat;
			$stats[$key]->update($intervals);
		}

		return [
			'hunger' => $stats['hunger']->getValue(),
			'sleepiness' => $stats['sleepiness']->getValue(),
			'happiness' => $stats['happiness']->getValue(),
			'state' => $this->getStateForStats($stats),
			// Only advance by whole intervals, so the leftover minutes count towards the next update.
			'last_update' => $this->pet->last_update + $intervals * $interval * 60,
		];
	}

	protected function determineState(): void
	{
		$this->pet->state = $this->getStateForStats($this->stats);
	}

	/**
	 * Returns the critical state keys joined with commas (e.g. 'hungry,tired'), or 'idle' when no stat is
	 * critical. The renderer and UserPets::getStateLabel() both read these keys.
	 *
	 * @param array<string, Hunger|Sleepiness|Happiness> $stats
	 */
	protected function getStateForStats(array $stats): string
	{
		$activeStates = [];

		foreach ($stats AS $stat)
		{
			if ($stat->isCritical())
			{
				$activeStates[] = $stat->getCriticalState();
			}
		}

		return $activeStates ? implode(',', $activeStates) : 'idle';
	}

	/**
	 * Syncs all stat objects back to the pet entity.
	 *
	 * This ensures that the pet entity always reflects the current values of all stats.
	 */
	protected function syncStats(): void
	{
		foreach ($this->stats AS $key => $stat)
		{
			$this->pet->$key = $stat->getValue();
		}
	}

	/**
	 * Performs a pet action.
	 *
	 * Updates the stats first, executes the action if it exists, syncs stats, determines state, and saves the pet.
	 *
	 * @param string $action The action to perform (e.g., 'feed', 'sleep', 'play')
	 * @throws PrintableException If saving the pet fails
	 */
	public function performAction(string $action): void
	{
		$this->updateStats();

		if (isset($this->actionMap[$action]))
		{
			($this->actionMap[$action])();
			$this->syncStats();
			$this->determineState();

			$petLeveling = new PetLeveling();
			$expAmount = $petLeveling->getExperienceForAction($action);

			/** @var UserPetsRepository $petsRepo */
			$petsRepo = \XF::repository('Sylphian\UserPets:UserPets');
			$petsRepo->awardPetExperience($this->pet->user_id, $expAmount);
		}
	}
}
