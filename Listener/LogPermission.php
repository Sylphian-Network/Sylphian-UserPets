<?php

namespace Sylphian\UserPets\Listener;

/**
 * Tells the Library which admin permission guards this add-on's logs. Registered on
 * sylphian_library_log_permission with the hint Sylphian/UserPets.
 */
class LogPermission
{
	public static function sylphianLibraryLogPermission(string $addonId, ?string &$permissionId): void
	{
		$permissionId = 'sylLib_sylphian_userpets';
	}
}
