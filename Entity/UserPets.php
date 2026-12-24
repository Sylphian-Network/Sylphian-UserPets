<?php

namespace Sylphian\UserPets\Entity;

use Sylphian\UserPets\Repository\UserPetsSpritesheetRepository;
use Sylphian\UserPets\Service\PetLeveling;
use Sylphian\UserPets\Service\PetManager;
use XF\Api\Result\EntityResult;
use XF\Entity\User;
use XF\Mvc\Entity\Entity;
use XF\Mvc\Entity\Structure;

/**
 * COLUMNS
 * @property int    $pet_id
 * @property int    $user_id
 * @property int    $level
 * @property int    $experience
 * @property int    $hunger
 * @property int    $sleepiness
 * @property int    $happiness
 * @property string $state
 * @property int    $last_update
 * @property int    $last_action_time
 * @property int    $last_duel_time
 * @property int    $created_at
 *
 * GETTERS
 * @property-read string $state_label
 * @property-read string|null $custom_name
 *
 * RELATIONS
 * @property User $User
 */
class UserPets extends Entity
{
	public const array STATES = ['idle', 'hungry', 'tired', 'unhappy'];

	public static function getStructure(Structure $structure): Structure
	{
		$structure->table = 'xf_user_pets';
		$structure->shortName = 'Sylphian\UserPets:UserPets';
		$structure->primaryKey = 'pet_id';
		$structure->columns = [
			'pet_id'     => ['type' => self::UINT, 'autoIncrement' => true],
			'user_id'    => ['type' => self::UINT, 'required' => true, 'api' => true],
			'level'      => ['type' => self::UINT, 'default' => 1, 'api' => true],
			'experience' => ['type' => self::UINT, 'default' => 0, 'api' => true],
			'hunger'     => ['type' => self::UINT, 'default' => 100, 'max' => 100],
			'sleepiness' => ['type' => self::UINT, 'default' => 100, 'max' => 100],
			'happiness'  => ['type' => self::UINT, 'default' => 100, 'max' => 100],
			'state'      => ['type' => self::STR, 'default' => 'idle', 'maxLength' => 30],
			'last_update' => ['type' => self::UINT, 'default' => 0],
			'last_action_time' => ['type' => self::UINT, 'default' => 0, 'api' => true],
			'last_duel_time' => ['type' => self::UINT, 'default' => 0, 'api' => true],
			'created_at' => ['type' => self::UINT, 'default' => \XF::$time, 'api' => true],
		];

		$structure->getters = [
			'state_label' => true,
			'custom_name' => false,
		];

		$structure->relations = [
			'User' => [
				'entity' => 'XF:User',
				'type' => self::TO_ONE,
				'conditions' => 'user_id',
				'primary' => true,
			],
		];

		return $structure;
	}

	/**
	 * @param string|null $state the stored state if null
	 * @return list<string> the state keys, or ['idle'] when none are known
	 */
	public function getStateKeys(?string $state = null): array
	{
		$keys = array_values(array_intersect(explode(',', $state ?? $this->state), self::STATES));

		return $keys ?: ['idle'];
	}

	public function getStateLabel(): string
	{
		$labels = array_map(
			fn (string $key) => \XF::phrase('sylphian_userpets_state_' . $key)->render(),
			$this->getStateKeys()
		);

		return implode(', ', $labels);
	}

	public function getCustomName(): ?string
	{
		$name = (string) ($this->User?->Profile?->custom_fields['syl_userpets_custom_name'] ?? '');

		return $name !== '' ? $name : null;
	}

	/**
	 * @param array{sprite_choice_map?: array<string, UserPetsSpritesheet>} $options
	 */
	protected function setupApiResultData(EntityResult $result, $verbosity = self::VERBOSITY_NORMAL, array $options = []): void
	{
		/** @var UserPetsSpritesheetRepository $spritesheetRepo */
		$spritesheetRepo = $this->repository(UserPetsSpritesheetRepository::class);
		$sprite = $spritesheetRepo->getRenderConfigForUser($this->User, true, $options['sprite_choice_map'] ?? null);
		unset($sprite['usingDefault']);

		$current = (new PetManager($this))->getCurrentStats();

		$result->skipColumn('pet_id');
		$result->includeGetter('custom_name');
		$result->includeExtra([
			'username' => $this->User?->username,
			'experience_to_next_level' => (new PetLeveling())->getExperienceNeededToLevelUp($this),
			'stats' => [
				'hunger' => $current['hunger'],
				'sleepiness' => $current['sleepiness'],
				'happiness' => $current['happiness'],
			],
			'state' => $this->getStateKeys($current['state']),
			'sprite' => $sprite,
			'last_update' => $current['last_update'],
		]);
	}

	protected function _preSave(): void
	{
		$this->hunger = max(0, min(100, $this->hunger));
		$this->sleepiness = max(0, min(100, $this->sleepiness));
		$this->happiness = max(0, min(100, $this->happiness));
	}
}
