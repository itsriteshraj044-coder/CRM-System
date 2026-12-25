<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\Model;

final class ApiKey extends Model
{
    protected static string $table = 'api_keys';
    protected static bool $softDeletes = false;
    protected static array $json = [];

    /**
     * Scopes a key can be limited to. "<module>:write" also allows reading that module.
     * A key whose `scopes` column is NULL has full access (keys created before scopes existed).
     */
    public const SCOPES = [
        'leads:read' => 'Read leads', 'leads:write' => 'Create / update / delete leads',
        'contacts:read' => 'Read contacts', 'contacts:write' => 'Create contacts',
        'deals:read' => 'Read deals', 'deals:write' => 'Create / update deals',
        'tasks:read' => 'Read tasks', 'tasks:write' => 'Create tasks',
    ];

    /** Decoded scopes of a key row: null = full access, otherwise the list of allowed scopes. */
    public static function scopesOf(array $key): ?array
    {
        if (!isset($key['scopes']) || $key['scopes'] === '') {
            return null;
        }
        $s = is_array($key['scopes']) ? $key['scopes'] : json_decode((string) $key['scopes'], true);
        return is_array($s) ? array_values(array_intersect(array_map('strval', $s), array_keys(self::SCOPES))) : [];
    }

    /** True when the scope list (null = full) allows $scope; write implies read for the same module. */
    public static function allows(?array $scopes, string $scope): bool
    {
        if ($scopes === null || in_array($scope, $scopes, true)) {
            return true;
        }
        [$module, $level] = array_pad(explode(':', $scope, 2), 2, '');
        return $level === 'read' && in_array($module . ':write', $scopes, true);
    }
}
