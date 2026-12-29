<?php

namespace App\Services;

use App\Models\Band;
use App\Models\ConnectedApp;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Connecting another app to a band (docs/connected-apps.md). The app sends an
 * owner to /connect; approving sends them back with a one-time code, which the
 * app's server swaps for a token. The code alone is useless: the swap also
 * needs the verifier whose SHA-256 the app gave at the start.
 */
class ConnectService
{
    public const CODE_MINUTES = 10;

    /**
     * The checked request, or null when it isn't a valid one from a known app.
     * The return check is what stops /connect sending people, and the code,
     * anywhere but the app's own callback.
     *
     * @param  array<string, mixed>  $input
     * @return array{app: string, name: string, return: string, state: string, challenge: string, external_id: string, external_name: string}|null
     */
    public function resolve(array $input): ?array
    {
        $value = fn (string $key): string => is_string($input[$key] ?? null) ? $input[$key] : '';
        $config = config('services.connect', [])[$value('app')] ?? null;

        if ($config === null
            || preg_match('/^[A-Za-z0-9_-]{16,128}$/D', $value('state')) !== 1
            || preg_match('/^[a-f0-9]{64}$/D', $value('challenge')) !== 1
            || preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $value('external_id')) !== 1
            || ! $this->allowed($value('return'), $config['hosts'], $config['path'])) {
            return null;
        }

        return [
            'app' => $value('app'),
            'name' => $config['name'],
            'return' => $value('return'),
            'state' => $value('state'),
            'challenge' => $value('challenge'),
            'external_id' => $value('external_id'),
            'external_name' => Str::limit(trim($value('external_name')), 100) ?: 'your band',
        ];
    }

    /**
     * Record the approval and give the URL that takes the code back to the app.
     *
     * @param  array{app: string, return: string, state: string, challenge: string, external_id: string, external_name: string}  $request
     */
    public function approve(array $request, Band $band, User $user): string
    {
        // Approvals nobody collected are just leftovers.
        ConnectedApp::whereNull('token_hash')->where('code_expires_at', '<', now())->delete();

        $code = Str::random(48);

        ConnectedApp::create([
            'band_id' => $band->id,
            'created_by' => $user->id,
            'app' => $request['app'],
            'external_id' => $request['external_id'],
            'external_name' => $request['external_name'],
            'code_hash' => hash('sha256', $code),
            'code_challenge' => $request['challenge'],
            'code_expires_at' => now()->addMinutes(self::CODE_MINUTES),
        ]);

        return $this->returnUrl($request['return'], ['code' => $code, 'state' => $request['state']]);
    }

    /** @param  array<string, string>  $query */
    public function returnUrl(string $url, array $query): string
    {
        return $url.'?'.http_build_query($query);
    }

    /**
     * Swap a code for the app's token, once. A new connection for the same
     * band on both sides replaces the old one.
     *
     * @return array{token: string, connection: ConnectedApp}|null
     */
    public function exchange(string $code, string $verifier): ?array
    {
        return DB::transaction(function () use ($code, $verifier): ?array {
            $connection = ConnectedApp::where('code_hash', hash('sha256', $code))->lockForUpdate()->first();

            if ($connection === null
                || $connection->code_expires_at->isPast()
                || ! hash_equals($connection->code_challenge, hash('sha256', $verifier))) {
                return null;
            }

            ConnectedApp::whereKeyNot($connection->id)
                ->where($connection->only('band_id', 'app', 'external_id'))
                ->delete();

            $token = Str::random(64);
            $connection->update([
                'code_hash' => null,
                'code_challenge' => null,
                'code_expires_at' => null,
                'token_hash' => hash('sha256', $token),
            ]);

            return ['token' => $token, 'connection' => $connection];
        });
    }

    /** A link the app gave to one of its own pages, or null if it goes anywhere else. */
    public function ownPage(string $app, ?string $url): ?string
    {
        return $url !== null && $this->onHost($url, config("services.connect.{$app}.hosts", [])) ? $url : null;
    }

    /** @param  list<string>  $hosts */
    private function allowed(string $url, array $hosts, string $path): bool
    {
        return $this->onHost($url, $hosts)
            && parse_url($url, PHP_URL_QUERY) === null
            && parse_url($url, PHP_URL_PATH) === $path;
    }

    /** @param  list<string>  $hosts */
    private function onHost(string $url, array $hosts): bool
    {
        if (strlen($url) > 2000 || preg_match('/[\s\\\\]/', $url) === 1) {
            return false;
        }

        $parts = parse_url($url);
        if ($parts === false || ($parts['scheme'] ?? null) !== 'https' || ! isset($parts['host'])
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['port']) || isset($parts['fragment'])) {
            return false;
        }

        foreach ($hosts as $pattern) {
            // `*` stands for one label of the host name and never matches a dot.
            $regex = '/^'.str_replace('\*', '[a-z0-9-]+', preg_quote(strtolower($pattern), '/')).'$/D';
            if (preg_match($regex, strtolower($parts['host'])) === 1) {
                return true;
            }
        }

        return false;
    }
}
