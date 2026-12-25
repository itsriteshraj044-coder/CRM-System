<?php
declare(strict_types=1);

namespace App\Controllers\Org;

use App\Controllers\Controller;
use App\Core\Auth;
use App\Core\Crypto;
use App\Core\DB;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\Tenant;
use App\Core\ValidationException;
use App\Models\ApiKey;
use App\Services\Audit;

/** REST API keys. Keys act as the employee who created them (same permissions & data scope). */
final class ApiKeyController extends Controller
{
    public function index(Request $request): Response
    {
        Auth::authorize('api.manage');
        $keys = DB::select('SELECT k.*, u.name AS user_name FROM api_keys k JOIN users u ON u.id = k.user_id WHERE k.organization_id = ? ORDER BY k.revoked_at IS NULL DESC, k.id DESC', [Tenant::id()]);
        return $this->view('org/api/index', ['title' => 'API keys', 'keys' => $keys, 'newKey' => Session::getFlash('new_api_key')]);
    }

    public function store(Request $request): Response
    {
        Auth::authorize('api.manage');
        $v = $this->validate($request, ['name' => 'required|max:120', 'expires_in' => 'nullable|in:30,90,365,never', 'access' => 'nullable|in:full,read,custom']);
        $scopes = self::scopesFromInput($v['access'] ?? 'full', (array) $request->input('scopes', []));
        if ($scopes === []) {
            throw new ValidationException(['scopes' => 'Choose at least one scope for a custom key.'], $request->all());
        }
        $token = 'nx_' . Crypto::randomToken(32);
        $days = $v['expires_in'] ?? 'never';
        $id = ApiKey::create([
            'user_id' => Auth::id(), 'name' => $v['name'], 'key_prefix' => substr($token, 0, 10), 'key_hash' => Crypto::hashToken($token),
            'scopes' => $scopes === null ? null : json_encode($scopes),
            'expires_at' => $days === 'never' ? null : gmdate('Y-m-d H:i:s', time() + 86400 * (int) $days),
        ]);
        Audit::log('api_key.created', 'api_key', $id, $v['name'] . ' (' . ($scopes === null ? 'full access' : implode(', ', $scopes)) . ')');
        Session::flash('new_api_key', $token);
        return $this->redirect('/api-keys', 'API key created. Copy it now – it will not be shown again.');
    }

    /** null = full access; "read" = every *:read scope; "custom" = the ticked known scopes. */
    public static function scopesFromInput(string $access, array $picked): ?array
    {
        return match ($access) {
            'read' => array_values(array_filter(array_keys(ApiKey::SCOPES), fn ($s) => str_ends_with($s, ':read'))),
            'custom' => array_values(array_intersect(array_keys(ApiKey::SCOPES), array_map('strval', array_filter($picked, 'is_scalar')))),
            default => null,
        };
    }

    public function revoke(Request $request, int $id): Response
    {
        Auth::authorize('api.manage');
        $key = ApiKey::findOrFail($id);
        ApiKey::update($id, ['revoked_at' => DB::now()]);
        Audit::log('api_key.revoked', 'api_key', $id, $key['name']);
        return $this->done($request, 'API key revoked.', '/api-keys');
    }
}
