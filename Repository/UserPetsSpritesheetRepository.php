<?php

namespace Sylphian\UserPets\Repository;

use Random\RandomException;
use Sylphian\Library\Repository\UserFieldRepository;
use Sylphian\UserPets\Entity\UserPetsSpritesheet;
use Sylphian\UserPets\Repository\Traits\FileSystemTrait;
use Sylphian\UserPets\Repository\Traits\MirrorOperationsTrait;
use Sylphian\UserPets\Repository\Traits\SpritesheetFinderTrait;
use XF\Entity\User;
use XF\Http\Upload;
use XF\Mvc\Entity\Repository;
use XF\PrintableException;
use XF\Util\File;

class UserPetsSpritesheetRepository extends Repository
{
	use FileSystemTrait;
	use MirrorOperationsTrait;
	use SpritesheetFinderTrait;

	/**
	 * Returns health info for the directories this repo uses.
	 *
	 * @return array{dirs: array<int, array{key:string,label:\XF\Phrase,path:string,exists:bool,readable:bool,writable:bool}>, hasIssues: bool}
	 */
	public function getPathHealth(): array
	{
		$targets = [
			[
				'key'   => 'primary',
				'label' => \XF::phrase('sylphian_userpets_path_primary'),
				'path'  => $this->getBasePath(),
			],
		];

		if ($this->isMirroringEnabled())
		{
			$targets[] = [
				'key'   => 'mirror',
				'label' => \XF::phrase('sylphian_userpets_path_mirror'),
				'path'  => $this->getDevMirrorPath(),
			];
		}

		$dirs = [];
		$hasIssues = false;
		foreach ($targets AS $t)
		{
			$path = $t['path'];
			$exists = is_dir($path);
			$readable = $exists && is_readable($path);
			$writable = $exists && is_writable($path);

			$dirs[] = [
				'key'      => $t['key'],
				'label'    => $t['label'],
				'path'     => $path,
				'exists'   => $exists,
				'readable' => $readable,
				'writable' => $writable,
			];

			if (!$exists || !$readable || !$writable)
			{
				$hasIssues = true;
			}
		}

		return [
			'dirs' => $dirs,
			'hasIssues' => $hasIssues,
		];
	}

	/**
	 * Get the absolute path to the primary spritesheet storage directory.
	 *
	 * @return string Absolute path under external data storage.
	 */
	protected function primaryPath(): string
	{
		return $this->getBasePath();
	}

	/**
	 * Get the absolute path to the development mirror directory.
	 *
	 * @return string Absolute path to the dev mirror.
	 */
	protected function mirrorPath(): string
	{
		return $this->getDevMirrorPath();
	}

	/**
	 * Build an index list combining database and filesystem entries.
	 * Each entry includes:
	 *   - name: string
	 *   - url: string
	 *   - size: int
	 *   - mtime: int
	 *   - entity: ?UserPetsSpritesheet
	 *   - exists: bool
	 *
	 * @return array<int,array<string,mixed>> List of spritesheet data for admin UI.
	 */
	public function buildIndexList(): array
	{
		$basePath = $this->getBasePath();
		$baseUrl  = $this->getBaseUrl();

		$dbRows = $this->finder('Sylphian\UserPets:UserPetsSpritesheet')->order(['title', 'filename'])->fetch();
		$dbByFile = [];
		/** @var UserPetsSpritesheet $row */
		foreach ($dbRows AS $row)
		{
			$dbByFile[$row->filename] = $row;
		}

		$files = [];
		$make = function (string $name, ?UserPetsSpritesheet $entity) use ($basePath, $baseUrl): array
		{
			$full = $basePath . DIRECTORY_SEPARATOR . $name;
			$exists = is_file($full);
			$size  = $exists ? filesize($full) : 0;
			$mtime = $exists ? filemtime($full) : 0;
			return [
				'name'   => $name,
				'url'    => rtrim($baseUrl, '/') . '/' . rawurlencode($name),
				'size'   => $size,
				'mtime'  => $mtime,
				'entity' => $entity,
				'exists' => $exists,
			];
		};

		foreach ($dbByFile AS $filename => $entity)
		{
			$files[$filename] = $make($filename, $entity);
		}

		if (is_dir($basePath))
		{
			$allow = ['png', 'gif', 'jpg', 'jpeg', 'webp'];
			try
			{
				$it = new \DirectoryIterator($basePath);
				foreach ($it AS $fi)
				{
					if ($fi->isDot() || !$fi->isFile())
					{
						continue;
					}
					$ext = strtolower($fi->getExtension());
					if (!in_array($ext, $allow, true))
					{
						continue;
					}
					$name = $fi->getFilename();
					if (!isset($files[$name]))
					{
						$files[$name] = $make($name, null);
					}
				}
			}
			catch (\Throwable $e)
			{
				\XF::logException($e, false, 'UserPets spritesheet scan failed: ');
			}
		}

		ksort($files, SORT_NATURAL | SORT_FLAG_CASE);
		return array_values($files);
	}

	/**
	 * Prepare spritesheet edit data for the admin form.
	 *
	 * @param string $filename File name being edited.
	 * @return array{
	 *     entity: UserPetsSpritesheet,
	 *     exists: bool,
	 *     fileUrl: string
	 * }
	 */
	public function prepareEditData(string $filename): array
	{
		$filename = trim($filename);
		$basePath = $this->getBasePath();
		$baseUrl  = $this->getBaseUrl();
		$full     = $basePath . DIRECTORY_SEPARATOR . $filename;
		$exists   = $this->isPlainFilename($filename) && is_file($full);

		$entity = $this->findByFilename($filename);
		if (!$entity)
		{
			/** @var UserPetsSpritesheet $entity */
			$entity = $this->em->create('Sylphian\UserPets:UserPetsSpritesheet');
			$entity->filename = $filename;
			$entity->title = pathinfo($filename, PATHINFO_FILENAME);
			$entity->frame_width = 192;
			$entity->frame_height = 192;
			$entity->frames_per_animation = 4;
			$entity->fps = 4;
			$entity->last_modified = $exists ? (filemtime($full) ?: 0) : 0;
		}

		return [
			'entity'  => $entity,
			'exists'  => $exists,
			'fileUrl' => rtrim($baseUrl, '/') . '/' . rawurlencode($filename),
		];
	}

	/**
	 * Save or update a spritesheet entity and its corresponding file.
	 *
	 * Handles:
	 *   - Renaming files.
	 *   - Uploading replacements.
	 *   - Validating extensions and filenames.
	 *   - Syncing mirrors.
	 *
	 * Returns an array containing either:
	 *   - `entity` => UserPetsSpritesheet on success
	 *   - `error`  => string on failure
	 *
	 * @param int $id Existing entity ID (0 if new).
	 * @param string $origFilename Previous filename (from form).
	 * @param array<string,mixed> $input Form input fields.
	 * @param Upload|null $upload Uploaded file instance or null.
	 * @return array{entity?:UserPetsSpritesheet,error?:\XF\Phrase}
	 */
	public function saveSpritesheet(int $id, string $origFilename, array $input, ?Upload $upload): array
	{
		$allowedExts = ['png','gif','jpg','jpeg','webp'];
		$sanitize = static function (string $name) use ($allowedExts): string
		{
			$name = trim($name);
			$name = basename($name);
			$name = preg_replace('/\s+/', ' ', $name);
			$ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
			if ($name === '' || !in_array($ext, $allowedExts, true))
			{
				return '';
			}
			return $name;
		};

		$basePath = $this->getBasePath();
		File::createDirectory($basePath, false);

		if ($origFilename !== '' && !$this->isPlainFilename($origFilename))
		{
			return ['error' => \XF::phrase('sylphian_userpets_error_invalid_file_path')];
		}

		$newFilename = $sanitize($input['filename'] ?? $origFilename);
		if (!$this->isPlainFilename($newFilename))
		{
			return ['error' => \XF::phrase('sylphian_userpets_error_invalid_filename')];
		}

		$origFull = $basePath . DIRECTORY_SEPARATOR . $origFilename;
		$newFull  = $basePath . DIRECTORY_SEPARATOR . $newFilename;

		$entity = $this->findById($id);
		if (!$entity && $origFilename !== '')
		{
			$entity = $this->findByFilename($origFilename);
		}
		if (!$entity)
		{
			/** @var UserPetsSpritesheet $entity */
			$entity = $this->em->create('Sylphian\UserPets:UserPetsSpritesheet');
		}

		$hasUpload = ($upload instanceof Upload) && $upload->isValid();
		if ($upload && !$upload->isValid())
		{
			return ['error' => \XF::phrase('sylphian_userpets_error_upload_invalid')];
		}
		if ($hasUpload)
		{
			$clientName = $upload->getFileName();
			$ext = strtolower(pathinfo($clientName, PATHINFO_EXTENSION));
			if (!in_array($ext, $allowedExts, true))
			{
				return ['error' => \XF::phrase('sylphian_userpets_error_upload_type_not_allowed')];
			}
		}

		$renaming  = ($newFilename !== $origFilename && $origFilename !== '');
		$origExists = (file_exists($origFull));

		if ($renaming && !$upload && !$origExists)
		{
			return ['error' => \XF::phrase('sylphian_userpets_error_rename_original_missing')];
		}

		$hasUpload = ($upload instanceof Upload) && $upload->isValid();
		if ($upload && !$upload->isValid())
		{
			return ['error' => \XF::phrase('sylphian_userpets_error_upload_invalid')];
		}

		if ($renaming && !$hasUpload && file_exists($newFull))
		{
			return ['error' => \XF::phrase('sylphian_userpets_error_filename_exists')];
		}

		if ($renaming && !$hasUpload)
		{
			if (!@rename($origFull, $newFull))
			{
				return ['error' => \XF::phrase('sylphian_userpets_error_rename_failed')];
			}

			$this->mirrorRename($origFilename, $newFilename);
		}

		if ($hasUpload)
		{
			$tmp = $upload->getTempFile();

			try
			{
				$randSuffix = bin2hex(random_bytes(6));
			}
			catch (RandomException)
			{
				$randSuffix = uniqid('fallback_', true);
			}

			$tmpTarget = $newFull . '.tmp-' . $randSuffix;

			try
			{
				if (file_exists($tmpTarget))
				{
					@unlink($tmpTarget);
				}
				File::copyFile($tmp, $tmpTarget);
				if (file_exists($newFull))
				{
					@unlink($newFull);
				}
				if (!@rename($tmpTarget, $newFull))
				{
					// Cleanup temp file if rename failed
					@unlink($tmpTarget);
					return ['error' => \XF::phrase('sylphian_userpets_error_write_failed')];
				}
			}
			catch (\Throwable $e)
			{
				@unlink($tmpTarget);
				return ['error' => \XF::phrase('sylphian_userpets_error_save_image_failed', ['error' => $e->getMessage()])];
			}

			if ($renaming && $origExists && $origFull !== $newFull)
			{
				@unlink($origFull);
			}
		}

		if (file_exists($newFull))
		{
			$this->mirrorCopyFromPrimary($newFilename);
			if ($renaming && $origFilename !== $newFilename)
			{
				$this->mirrorDelete($origFilename);
			}
		}

		$existing = $this->findByFilename($newFilename);
		if ($existing && (!$entity->exists() || $existing->spritesheet_id !== $entity->spritesheet_id))
		{
			return ['error' => \XF::phrase('sylphian_userpets_error_spritesheet_exists')];
		}

		$entity->filename = $newFilename;
		$entity->title = (string) ($input['title'] ?? '');
		$entity->frame_width = max(1, (int) ($input['frame_width'] ?? 1));
		$entity->frame_height = max(1, (int) ($input['frame_height'] ?? 1));
		$entity->frames_per_animation = max(1, (int) ($input['frames_per_animation'] ?? 1));
		$entity->fps = max(1, (int) ($input['fps'] ?? 1));
		$entity->last_modified = file_exists($newFull) ? (filemtime($newFull) ?: 0) : 0;

		try
		{
			$entity->save(true, false);
			try
			{
				$this->syncUserFieldOptions();
			}
			catch (\Throwable $e)
			{
				\XF::logException($e);
			}
		}
		catch (PrintableException|\Exception $e)
		{
			return ['error' => \XF::phrase('sylphian_userpets_error_save_failed', ['error' => $e->getMessage()])];
		}

		return ['entity' => $entity];
	}

	/**
	 * Delete a spritesheet by filename from both disk and database.
	 *
	 * @param string $filename File name (with extension).
	 * @return true|string True on success, or error message on failure.
	 */
	public function deleteByFilename(string $filename): true|string
	{
		$filename = trim($filename);
		if ($filename === '')
		{
			return \XF::phrase('sylphian_userpets_error_no_file_specified')->render();
		}

		if (!$this->isPlainFilename($filename))
		{
			return \XF::phrase('sylphian_userpets_error_invalid_file_path')->render();
		}

		$fullPath = $this->getBasePath() . DIRECTORY_SEPARATOR . $filename;

		$entity = $this->findByFilename($filename);

		$errors = [];
		if (is_file($fullPath))
		{
			try
			{
				@unlink($fullPath);
			}
			catch (\Throwable $e)
			{
				$errors[] = \XF::phrase('sylphian_userpets_error_delete_file_failed', ['error' => $e->getMessage()])->render();
			}
		}

		if ($entity)
		{
			try
			{
				$entity->delete();
			}
			catch (\Throwable $e)
			{
				$errors[] = \XF::phrase('sylphian_userpets_error_delete_record_failed', ['error' => $e->getMessage()])->render();
			}
		}

		$this->mirrorDelete($filename);

		if ($errors)
		{
			return implode("\n", $errors);
		}

		try
		{
			$this->syncUserFieldOptions();
		}
		catch (\Throwable $e)
		{
			\XF::logException($e);
		}

		return true;
	}

	public function syncUserFieldOptions(): array
	{
		$choices = $this->buildSpritesheetChoices();
		/** @var UserFieldRepository $sylRepo */
		$sylRepo = $this->repository('Sylphian\\Library:UserFieldRepository');
		return $sylRepo->updateChoicesIfChanged('syl_userpets_spritesheet', $choices);
	}

	/**
	 * @return array<string, string> choice key => label, as stored on the user field
	 */
	public function buildSpritesheetChoices(): array
	{
		$map = $this->getChoiceMap();

		$stemCounts = [];
		foreach ($map AS $row)
		{
			$stem = $this->makeChoiceKeyBase($row->filename);
			$stemCounts[$stem] = ($stemCounts[$stem] ?? 0) + 1;
		}

		$choices = [];
		foreach ($map AS $key => $row)
		{
			$label = $row->title ?: pathinfo($row->filename, PATHINFO_FILENAME);
			if ($stemCounts[$this->makeChoiceKeyBase($row->filename)] > 1)
			{
				$label .= ' (' . strtolower(pathinfo($row->filename, PATHINFO_EXTENSION)) . ')';
			}
			$choices[$key] = $label;
		}

		return $choices;
	}

	/**
	 * Choice keys are derived from the filename and lose its case and extension, so the
	 * real file can only be found through this map.
	 *
	 * @return array<string, UserPetsSpritesheet> choice key => row
	 */
	public function getChoiceMap(): array
	{
		$rows = $this->finder('Sylphian\\UserPets:UserPetsSpritesheet')
			->order(['title', 'filename'])
			->fetch();

		$map = [];
		$used = [];
		foreach ($rows AS $row)
		{
			$map[$this->makeSafeChoiceKey($row->filename, $used)] = $row;
		}

		return $map;
	}

	/**
	 * Accepts a choice key or a legacy filename value such as `sylphian_spritesheet.png`.
	 *
	 * @param array<string, UserPetsSpritesheet>|null $choiceMap from getChoiceMap(), to save a query
	 */
	public function resolveChoiceKey(string $value, ?array $choiceMap = null): ?string
	{
		$value = trim($value);
		if ($value === '')
		{
			return null;
		}

		$map = $choiceMap ?? $this->getChoiceMap();
		if (isset($map[$value]))
		{
			return $value;
		}

		$key = $this->makeChoiceKeyBase($value);
		return isset($map[$key]) ? $key : null;
	}

	/**
	 * Resolves the spritesheet a user's pet is drawn with, falling back to the default when their choice
	 * is blank or its file or record is missing.
	 *
	 * @param array<string, UserPetsSpritesheet>|null $choiceMap from getChoiceMap(), to save a query
	 * @return array{url: string, title: string, frame_width: int, frame_height: int, frames_per_animation: int, fps: int, usingDefault: bool}
	 */
	public function getRenderConfigForUser(?User $user, bool $canonical = false, ?array $choiceMap = null): array
	{
		$choiceMap ??= $this->getChoiceMap();
		$basePath = rtrim($this->getBasePath(), DIRECTORY_SEPARATOR);

		$usableRow = function (string $value) use ($choiceMap, $basePath): ?UserPetsSpritesheet
		{
			$key = $this->resolveChoiceKey($value, $choiceMap);
			$row = $key !== null ? $choiceMap[$key] : null;
			return ($row && is_file($basePath . DIRECTORY_SEPARATOR . $row->filename)) ? $row : null;
		};

		$selected = $user?->user_id
			? $usableRow((string) ($user->Profile->custom_fields['syl_userpets_spritesheet'] ?? ''))
			: null;

		$spritesheet = $selected
			?? $usableRow((string) \XF::options()->sylphian_userpets_default_spritesheet)
			?? $usableRow('sylphian_spritesheet');

		$filename = $spritesheet?->filename ?? 'sylphian_spritesheet.png';

		return [
			'url' => rtrim($this->getBaseUrl($canonical), '/') . '/' . rawurlencode($filename),
			'title' => $spritesheet?->title ?: pathinfo($filename, PATHINFO_FILENAME),
			'frame_width' => $spritesheet?->frame_width ?: 192,
			'frame_height' => $spritesheet?->frame_height ?: 192,
			'frames_per_animation' => $spritesheet?->frames_per_animation ?: 4,
			'fps' => $spritesheet?->fps ?: 4,
			'usingDefault' => !$selected,
		];
	}

	protected function makeChoiceKeyBase(string $filename): string
	{
		$base = strtolower(preg_replace('/[^a-zA-Z0-9_]/', '_', pathinfo($filename, PATHINFO_FILENAME)));
		return trim($base, '_') ?: 'sprite';
	}

	protected function makeSafeChoiceKey(string $filename, array &$used): string
	{
		$base = $this->makeChoiceKeyBase($filename);

		$key = $base;
		$i = 1;
		while (isset($used[$key]))
		{
			$key = $base . '_' . $i++;
		}

		$used[$key] = true;
		return $key;
	}

}
