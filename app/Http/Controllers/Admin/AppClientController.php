<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ApplicationLog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\View\View;
use Laravel\Passport\Client;
use Laravel\Passport\ClientRepository;
use Laravel\Passport\Passport;

/**
 * @author  Rajeev Prakash
 * @purpose Admin panel Apps: register OAuth clients (password / client credentials), show the secret once, rotate it, revoke / restore, active sessions per app.
 */
final class AppClientController extends Controller
{
    private const array GRANTS = ['password' => 'Password (users log in)', 'client_credentials' => 'Client credentials (server to server)'];

    public function __construct(private readonly ClientRepository $clients) {}

    public function index(): View
    {
        $apps = Passport::client()->newQuery()->orderBy('revoked')->orderBy('name')->get();

        return view('admin.apps.index', ['apps' => $apps, 'usage' => $this->usage(), 'grants' => self::GRANTS]);
    }

    public function show(string $app): View
    {
        return $this->page($this->find($app));
    }

    public function store(Request $request): View
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'grant' => ['required', 'in:' . implode(',', array_keys(self::GRANTS))],
            'confidential' => ['boolean'],
        ]);

        // A client-credentials app is always confidential: the secret is its only credential.
        $client = $data['grant'] === 'password'
            ? $this->clients->createPasswordGrantClient($data['name'], 'users', $request->boolean('confidential'))
            : $this->clients->createClientCredentialsGrantClient($data['name']);

        ApplicationLog::record('oauth_app', 'created', null, ['app_id' => $client->getKey(), 'name' => $client->name, 'grant' => $data['grant'], 'confidential' => $client->confidential()]);

        return $this->withSecret($client, "App {$client->name} registered.");
    }

    public function update(Request $request, string $app): RedirectResponse
    {
        $client = $this->find($app);
        $client->forceFill($request->validate(['name' => ['required', 'string', 'max:100']]))->save();
        $changes = ApplicationLog::diff($client);
        $this->audit($client, 'updated', $changes ? ['changes' => $changes] : null);

        return back()->with('status', 'App renamed.');
    }

    public function rotate(string $app): View|RedirectResponse
    {
        $client = $this->find($app);

        if (! $client->confidential()) {
            return back()->withErrors(['app' => 'A public app has no secret to rotate.']);
        }

        $this->clients->regenerateSecret($client);
        $this->audit($client, 'secret_rotated');

        return $this->withSecret($client, 'New secret issued; the old one no longer works.');
    }

    public function revoke(string $app): RedirectResponse
    {
        $client = $this->find($app);
        $tokens = Passport::token()->newQuery()->where('client_id', $client->getKey())->where('revoked', false);

        Passport::refreshToken()->newQuery()->whereIn('access_token_id', (clone $tokens)->select('id'))->update(['revoked' => true]);
        $signedOut = $tokens->update(['revoked' => true]);
        $client->forceFill(['revoked' => true])->save();
        Cache::forget('oauth-apps:usage');
        $this->audit($client, 'revoked', ['tokens_revoked' => $signedOut]);

        return back()->with('status', "App {$client->name} revoked; {$signedOut} token(s) stopped working.");
    }

    public function restore(string $app): RedirectResponse
    {
        $client = $this->find($app);
        $client->forceFill(['revoked' => false])->save();
        $this->audit($client, 'restored');

        return back()->with('status', "App {$client->name} restored. Its users must log in again.");
    }

    private function find(string $id): Client
    {
        return Passport::client()->newQuery()->findOrFail($id);
    }

    /** App ids are UUIDs and record_id is numeric, so the id travels in the values. */
    private function audit(Client $client, string $action, ?array $values = []): void
    {
        if ($values !== null) {
            ApplicationLog::record('oauth_app', $action, null, ['app_id' => $client->getKey(), 'name' => $client->name, ...$values]);
        }
    }

    private function page(Client $client, ?string $plainSecret = null): View
    {
        return view('admin.apps.show', ['app' => $client, 'usage' => $this->usage()->get($client->getKey()), 'grants' => self::GRANTS, 'plainSecret' => $plainSecret]);
    }

    /** The plain secret exists only on this request: rendered straight into this response, never flashed into the session store. */
    private function withSecret(Client $client, string $status): View
    {
        session()->now('status', $status);

        return $this->page($client, $client->plainSecret);
    }

    /** Live sessions per app (a token counts while it or its refresh token is still usable), keyed by client id; one grouped query, cached 1 min. */
    private function usage(): Collection
    {
        return collect(Cache::remember('oauth-apps:usage', 60, static fn (): array => Passport::token()->newQuery()
            ->selectRaw('client_id, count(*) as sessions, count(distinct user_id) as users, count(distinct device_id) as devices')
            ->where('revoked', false)
            ->where(fn (Builder $q) => $q->where('expires_at', '>', now())
                ->orWhereHas('refreshToken', fn (Builder $r) => $r->where('revoked', false)->where('expires_at', '>', now())))
            ->groupBy('client_id')
            ->get()
            ->keyBy('client_id')
            // Plain arrays: objects do not come back from the cache (cache.serializable_classes = false).
            ->map(static fn ($row): array => array_map(intval(...), $row->only(['sessions', 'users', 'devices'])))
            ->all()));
    }
}
