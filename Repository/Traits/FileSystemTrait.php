<?php

namespace Sylphian\UserPets\Repository\Traits;

use XF\Util\File;

trait FileSystemTrait
{
	public function getBasePath(): string
	{
		$dataRoot = rtrim(\XF::app()->config('externalDataPath'), DIRECTORY_SEPARATOR);
		return File::canonicalizePath("$dataRoot/assets/sylphian/userpets/spritesheets");
	}

	/**
	 * Request values must pass this before they are joined to a spritesheet directory path.
	 */
	public function isPlainFilename(string $name): bool
	{
		return $name !== ''
			&& $name === basename($name)
			&& !str_starts_with($name, '.')
			&& strpbrk($name, "/\\\0") === false
			&& in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), ['png', 'gif', 'jpg', 'jpeg', 'webp'], true);
	}

	public function getBaseUrl(bool $canonical = false): string
	{
		return \XF::app()->applyExternalDataUrl('assets/sylphian/userpets/spritesheets', $canonical);
	}

	public function getDevMirrorPath(): string
	{
		$addonsRoot = rtrim(\XF::getAddOnDirectory(), DIRECTORY_SEPARATOR);
		return File::canonicalizePath(
			$addonsRoot . DIRECTORY_SEPARATOR
			. 'Sylphian' . DIRECTORY_SEPARATOR
			. 'UserPets' . DIRECTORY_SEPARATOR
			. '_files' . DIRECTORY_SEPARATOR
			. 'data' . DIRECTORY_SEPARATOR
			. 'assets' . DIRECTORY_SEPARATOR
			. 'sylphian' . DIRECTORY_SEPARATOR
			. 'userpets' . DIRECTORY_SEPARATOR
			. 'spritesheets'
		);
	}
}
