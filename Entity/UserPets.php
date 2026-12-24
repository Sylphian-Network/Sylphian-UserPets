<?php

namespace Sylphian\UserPets\Entity;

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
			'user_id'    => ['type' => self::UINT, 'required' => true],
			'level'      => ['type' => self::UINT, 'default' => 1],
			'experience' => ['type' => self::UINT, 'default' => 0],
			'hunger'     => ['type' => self::UINT, 'default' => 100, 'max' => 100],
			'sleepiness' => ['type' => self::UINT, 'default' => 100, 'max' => 100],
			'happiness'  => ['type' => self::UINT, 'default' => 100, 'max' => 100],
			'state'      => ['type' => self::STR, 'default' => 'idle', 'maxLength' => 30],
			'last_update' => ['type' => self::UINT, 'default' => 0],
			'last_action_time' => ['type' => self::UINT, 'default' => 0],
			'last_duel_time' => ['type' => self::UINT, 'default' => 0],
			'created_at' => ['type' => self::UINT, 'default' => \XF::$time],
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
	 * @return list<string> the stored state keys, or ['idle'] when none are known
	 */
	public function getStateKeys(): array
	{
		$keys = array_values(array_intersect(explode(',', $this->state), self::STATES));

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

	protected function _preSave(): void
	{
		$this->hunger = max(0, min(100, $this->hunger));
		$this->sleepiness = max(0, min(100, $this->sleepiness));
		$this->happiness = max(0, min(100, $this->happiness));
	}
}
