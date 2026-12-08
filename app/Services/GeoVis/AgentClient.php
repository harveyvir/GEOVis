<?php

namespace App\Services\GeoVis;

use App\Models\Setting;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * HTTP client for the host agent (collectors/geovis_agent.py).
 *
 * Control plane only: start a job, poll its status, cancel it, open
 * the browser for an account, check an account's Doubao session. The
 * agent never touches the database and results cross through the
 * shared data dir, so this client never sends or receives captures.
 *
 * The agent listens on all interfaces and the app reaches it as
 * host.docker.internal (see config/collectors.php); the shared bearer
 * token is what keeps that port private. `/health` needs no auth
 * (version + account ids + current job only); `/jobs*` and
 * `/accounts/*` take the shared bearer token: environment first, else
 * the `agent.token` setting, else the token the agent generated into
 * its own config file (bind-mounted at collectors/agent.json).
 *
 * Every method is safe to call when the agent is down: `health()` and
 * `session()` return null, the job/browser methods throw
 * AgentUnreachableException. All calls go through the Http facade, so
 * tests fake them with `Http::fake()`.
 */
final class AgentClient
{
    public function url(): string
    {
        return rtrim((string) config('collectors.agent.url', 'http://host.docker.internal:18900'), '/');
    }

    public function token(): ?string
    {
        $fromEnv = trim((string) config('collectors.agent.token', ''));
        if ($fromEnv !== '') {
            return $fromEnv;
        }

        $fromSetting = Setting::get('agent.token');
        if ($fromSetting !== null && $fromSetting !== '') {
            return $fromSetting;
        }

        return $this->tokenFromAgentConfig();
    }

    /**
     * The token the agent generated on first run, read from its own
     * config file (bind-mounted into the container). This is what makes
     * setup zero-config: the app finds the token without anyone
     * copying it between files. Any failure to read it is a plain
     * miss, not an error — the caller treats a null token as "no auth".
     */
    private function tokenFromAgentConfig(): ?string
    {
        $path = (string) config('collectors.agent.token_file', '');
        if ($path === '' || ! is_file($path)) {
            return null;
        }

        $decoded = json_decode((string) file_get_contents($path), true);
        if (! is_array($decoded)) {
            return null;
        }

        $token = trim((string) ($decoded['token'] ?? ''));

        return $token !== '' ? $token : null;
    }

    /**
     * @return array{status: string, version?: string, accounts?: list<string>, current_job?: array|null}|null
     */
    public function health(): ?array
    {
        try {
            $response = Http::timeout(3)->connectTimeout(2)
                ->acceptJson()
                ->get($this->url().'/health');
        } catch (Throwable) {
            return null;
        }

        if (! $response->successful()) {
            return null;
        }

        $data = $response->json();

        return is_array($data) ? $data : null;
    }

    /**
     * Start a collection job. Paths in the payload are relative to
     * the shared data dir — the agent runs on the host, where the
     * same tree lives at a different absolute path.
     *
     * @param  array{job_id: string, account_id: string, run_dir: string, prompts: string, entities: string, limit: int}  $payload
     */
    public function createJob(array $payload): array
    {
        try {
            $response = $this->pendingRequest()->post($this->url().'/jobs', $payload);
        } catch (ConnectionException $exception) {
            throw new AgentUnreachableException('The collection agent is not reachable.', 0, $exception);
        }

        return $this->decodeJobResponse($response, 'start the collection');
    }

    /** @return array<string, mixed> */
    public function getJob(string $jobId): array
    {
        try {
            $response = $this->pendingRequest()->get($this->url().'/jobs/'.urlencode($jobId));
        } catch (ConnectionException $exception) {
            throw new AgentUnreachableException('The collection agent is not reachable.', 0, $exception);
        }

        if ($response->status() === 404) {
            throw new AgentException("Unknown collection job: {$jobId}");
        }

        return $this->decodeJobResponse($response, 'check the collection');
    }

    /** @return array<string, mixed> */
    public function cancelJob(string $jobId): array
    {
        try {
            $response = $this->pendingRequest()->post($this->url().'/jobs/'.urlencode($jobId).'/cancel');
        } catch (ConnectionException $exception) {
            throw new AgentUnreachableException('The collection agent is not reachable.', 0, $exception);
        }

        return $this->decodeJobResponse($response, 'cancel the collection');
    }

    /**
     * Open Chrome with the account's profile (Connect Doubao). The
     * agent reuses a running Chrome when the account's CDP port
     * already answers; otherwise it starts one and waits for CDP.
     * A launch can take ~30s, so this call allows a longer timeout.
     *
     * @return array{account_id: string, browser_running: bool, already_running: bool}
     */
    public function openBrowser(string $accountId): array
    {
        try {
            $response = $this->pendingRequest(45)->post($this->url().'/accounts/'.urlencode($accountId).'/open-browser');
        } catch (ConnectionException $exception) {
            throw new AgentUnreachableException('The collection agent is not reachable.', 0, $exception);
        }

        return $this->decodeJobResponse($response, 'open the browser');
    }

    /**
     * Is the Doubao session alive for this account? Null when the
     * agent is down or the check itself failed — same convention as
     * health(): the caller treats null as "unknown", not "not
     * connected". The agent's check can take a minute on a cold
     * start, so this call allows a longer timeout than the rest.
     *
     * @return array{account_id: string, connected: bool, reason: string|null, browser_running: bool}|null
     */
    public function session(string $accountId): ?array
    {
        try {
            $response = $this->pendingRequest(75)->get($this->url().'/accounts/'.urlencode($accountId).'/session');
        } catch (Throwable) {
            return null;
        }

        if (! $response->successful()) {
            return null;
        }

        $data = $response->json();

        return is_array($data) ? $data : null;
    }

    private function pendingRequest(int $timeout = 10): PendingRequest
    {
        $request = Http::timeout($timeout)->connectTimeout(3)->acceptJson()->asJson();
        $token = $this->token();
        if ($token !== null && $token !== '') {
            $request->withToken($token);
        }

        return $request;
    }

    /** @return array<string, mixed> */
    private function decodeJobResponse(Response $response, string $action): array
    {
        $data = $response->json();
        if ($response->successful() && is_array($data)) {
            return $data;
        }

        $reason = is_array($data) && is_string($data['error'] ?? null) && $data['error'] !== ''
            ? (string) $data['error']
            : "The agent could not {$action} (HTTP {$response->status()}).";

        throw new AgentException($reason);
    }
}
