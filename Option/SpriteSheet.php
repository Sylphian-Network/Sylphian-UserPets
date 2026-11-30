<?php

namespace Sylphian\UserPets\Option;

use Sylphian\UserPets\Repository\UserPetsSpritesheetRepository;
use XF\Entity\Option;
use XF\Option\AbstractOption;

class SpriteSheet extends AbstractOption
{
	public static function renderOption(Option $option, array $htmlParams): string
	{
		$data = static::getSelectData($option, $htmlParams);

		return static::getTemplater()->formSelectRow(
			$data['controlOptions'],
			$data['choices'],
			$data['rowOptions']
		);
	}

	public static function verifyOption(&$value): bool
	{
		$value = trim((string) $value);

		if ($value === '')
		{
			return true;
		}

		/** @var UserPetsSpritesheetRepository $repo */
		$repo = \XF::repository('Sylphian\\UserPets:UserPetsSpritesheetRepository');
		$key = $repo->resolveChoiceKey($value);

		if ($key === null)
		{
			return false;
		}

		$value = $key;
		return true;
	}

	protected static function getSelectData(Option $option, array $htmlParams): array
	{
		$choices = static::getSpritesheetOptions($option, $htmlParams);

		return [
			'choices' => $choices,
			'controlOptions' => static::getControlOptions($option, $htmlParams),
			'rowOptions' => static::getRowOptions($option, $htmlParams),
		];
	}

	public static function getSpritesheetOptions(Option $option, array &$htmlParams): array
	{
		/** @var UserPetsSpritesheetRepository $repository */
		$repository = \XF::repository('Sylphian\\UserPets:UserPetsSpritesheetRepository');
		$spriteSheets = $repository->buildSpritesheetChoices();

		$options = [];
		foreach ($spriteSheets AS $file => $label)
		{
			$options[] = [
				'value' => $file,
				'label' => $label,
			];
		}

		return $options;
	}
}
