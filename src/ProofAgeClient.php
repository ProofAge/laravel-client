<?php

namespace ProofAge\Laravel;

use Exception;
use GuzzleHttp\Middleware;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use ProofAge\Laravel\Exceptions\AuthenticationException;
use ProofAge\Laravel\Exceptions\ProofAgeException;
use ProofAge\Laravel\Exceptions\ValidationException;
use ProofAge\Laravel\Resources\VerificationResource;
use ProofAge\Laravel\Resources\WorkspaceResource;
use Psr\Http\Message\RequestInterface;
use Symfony\Component\HttpFoundation\Response as SymfonyResponseAlias;

class ProofAgeClient
{
    protected array $config;

    public function __construct(array $config = [])
    {
        $this->config = array_merge([
            'timeout' => 30,
            'retry_attempts' => 3,
            'retry_delay' => 1000,
            'download_retry_attempts' => 1,
        ], $config);

        $this->validateConfig();
    }

    public function workspace(): WorkspaceResource
    {
        return new WorkspaceResource($this);
    }

    public function verifications(?string $id = null): VerificationResource
    {
        return new VerificationResource($this, $id);
    }

    public function makeRequest(string $method, string $endpoint, array $data = [], array $files = []): Response
    {
        $response = $this->sendOnce($method, $endpoint, $data, $files);

        // The API accepts a timestamped request other than GET/HEAD once. Two identical requests signed
        // in the same second (or a retry within the second) are refused with 401 REPLAYED_REQUEST before
        // anything ran; sign again in the next second and send once more.
        if (! in_array(strtoupper($method), ['GET', 'HEAD'], true)
            && $response->status() === SymfonyResponseAlias::HTTP_UNAUTHORIZED
            && $response->json('error.code') === 'REPLAYED_REQUEST') {
            usleep(1_000_000 - (int) (fmod(microtime(true), 1) * 1_000_000) + 20_000);
            $response = $this->sendOnce($method, $endpoint, $data, $files);
        }

        return $this->handleResponse($response);
    }

    protected function sendOnce(string $method, string $endpoint, array $data, array $files): Response
    {
        $url = $this->buildUrl($endpoint);

        $request = $this->newHttpRequest()->withHeaders([
            'X-API-Key' => $this->config['api_key'],
        ]);

        if (! empty($files)) {
            $request = $this->signEachAttempt($request, $this->canonicalRequestForFiles($method, $endpoint, $data, $files));

            foreach ($files as $name => $file) {
                if ($file instanceof UploadedFile) {
                    $request = $request->attach($name, file_get_contents($file->getRealPath()), $file->getClientOriginalName());
                } elseif (is_string($file) && file_exists($file)) {
                    $request = $request->attach($name, file_get_contents($file), basename($file));
                }
            }

            $response = $request->post($url, $data);
        } else {
            // JSON: serialize body once, sign raw bytes, send the same bytes
            $rawBody = ! empty($data) ? json_encode($data) : '';
            $request = $this->signEachAttempt($request, $this->canonicalRequest($method, $endpoint, $rawBody));

            if ($rawBody !== '') {
                $response = $request
                    ->withHeader('Content-Type', 'application/json')
                    ->send($method, $url, ['body' => $rawBody]);
            } else {
                $response = $request->send($method, $url);
            }
        }

        return $response;
    }

    /**
     * Fetch a binary endpoint without JSON decoding.
     *
     * The public API signs GET requests over method + path with an empty body,
     * which is exactly what a bodyless GET sends, so signing is unchanged. What
     * differs from makeRequest() is that the response body is never decoded and,
     * unless a $sink is given, never buffered in memory.
     *
     * @param  string|null  $sink  Absolute path to stream the body into. When null the
     *                             body is returned as a lazily-read PSR-7 stream.
     */
    public function makeStreamedRequest(string $method, string $endpoint, ?string $sink = null): Response
    {
        $url = $this->buildUrl($endpoint);

        $request = $this->signEachAttempt($this->newDownloadHttpRequest()->withHeaders([
            'X-API-Key' => $this->config['api_key'],
            'Accept' => '*/*',
        ]), $this->canonicalRequest($method, $endpoint, ''));

        $request = $sink === null
            ? $request->withOptions(['stream' => true])
            : $request->sink($sink);

        return $this->handleResponse($request->send($method, $url));
    }

    protected function validateConfig(): void
    {
        if (empty($this->config['api_key'])) {
            throw new ProofAgeException('API key is required');
        }

        if (empty($this->config['secret_key'])) {
            throw new ProofAgeException('Secret key is required');
        }

        if (empty($this->config['base_url'])) {
            throw new ProofAgeException('Base URL is required');
        }
    }

    protected function newHttpRequest(): PendingRequest
    {
        return Http::timeout($this->config['timeout'])
            ->retry(
                times: $this->config['retry_attempts'],
                sleepMilliseconds: $this->config['retry_delay'],
                when: function (Exception $exception, $request) {
                    if ($exception instanceof ConnectionException) {
                        return true;
                    }

                    if ($exception instanceof RequestException) {
                        $response = $exception->response;

                        if ($response && $response->status() >= 400 && $response->status() < 500) {
                            return $response->status() === SymfonyResponseAlias::HTTP_TOO_MANY_REQUESTS;
                        }
                    }

                    return true;
                },
                throw: false,
            )
            ->acceptJson();
    }

    /**
     * Retry policy for downloads, deliberately different from newHttpRequest().
     *
     * A download runs from a queue whose own backoff owns the wait, so an
     * in-process retry is not free: on 429 it spends the same per-minute budget
     * that just refused us, and any sleep blocks the worker rather than
     * releasing the job. Honouring Retry-After here would block it for longer
     * still. So HTTP statuses are never retried — the caller's queue decides —
     * and only a genuine connection failure is, if the operator raises
     * download_retry_attempts above the default of 1 (no retries at all).
     *
     * The interactive path keeps its 3 quick retries: there a user is waiting
     * and there is no queue to hand the wait to.
     */
    protected function newDownloadHttpRequest(): PendingRequest
    {
        return Http::timeout($this->config['timeout'])
            ->retry(
                times: max(1, (int) ($this->config['download_retry_attempts'] ?? 1)),
                sleepMilliseconds: $this->config['retry_delay'],
                when: fn (Exception $exception) => $exception instanceof ConnectionException,
                throw: false,
            );
    }

    protected function buildUrl(string $endpoint): string
    {
        $baseUrl = rtrim($this->config['base_url'], '/');
        $version = $this->config['version'];
        $endpoint = ltrim($endpoint, '/');

        return "{$baseUrl}/{$version}/{$endpoint}";
    }

    /**
     * Adds X-Timestamp and X-HMAC-Signature to every attempt of the request.
     *
     * The API verifies the signature over "{X-Timestamp}." followed by the canonical string below
     * (accepted within 300 seconds, and a timestamped request other than GET/HEAD only once, as
     * 401 REPLAYED_REQUEST otherwise). The timestamp is read when each attempt is sent, so a retry
     * is signed afresh and is not refused as a replay.
     */
    protected function signEachAttempt(PendingRequest $request, string $canonicalRequest): PendingRequest
    {
        $secret = $this->config['secret_key'];

        return $request->withMiddleware(Middleware::mapRequest(
            static function (RequestInterface $request) use ($secret, $canonicalRequest): RequestInterface {
                $timestamp = (string) time();

                return $request
                    ->withHeader('X-Timestamp', $timestamp)
                    ->withHeader('X-HMAC-Signature', hash_hmac('sha256', $timestamp.'.'.$canonicalRequest, $secret));
            }
        ));
    }

    /**
     * Canonical string of a request without files: method + path + the raw body bytes.
     */
    protected function canonicalRequest(string $method, string $endpoint, string $rawBody = ''): string
    {
        $method = strtoupper($method);
        $path = '/'.$this->config['version'].'/'.ltrim($endpoint, '/');

        return $method.$path.$rawBody;
    }

    /**
     * Canonical string of a multipart request: method + path, the sorted fields as an RFC 3986 query,
     * and the sorted SHA-256 hashes of the files.
     */
    protected function canonicalRequestForFiles(string $method, string $endpoint, array $data, array $files): string
    {
        $method = strtoupper($method);
        $path = '/'.$this->config['version'].'/'.ltrim($endpoint, '/');

        $fields = $this->canonicalizeArrayForQuery($data);
        $fieldsString = http_build_query($fields, '', '&', PHP_QUERY_RFC3986);

        $fileHashes = $this->collectFileHashes($files);
        sort($fileHashes);

        return $method.$path."\n".$fieldsString."\n".implode(',', $fileHashes);
    }

    /**
     * HMAC of a non-file request. With a timestamp the signed string starts with "{timestamp}.";
     * without one it is the legacy canonical string alone.
     */
    protected function generateHmacSignature(string $method, string $endpoint, string $rawBody = '', ?string $timestamp = null): string
    {
        return $this->hmac($this->canonicalRequest($method, $endpoint, $rawBody), $timestamp);
    }

    /**
     * HMAC of a multipart request with files; see generateHmacSignature() for the timestamp.
     */
    protected function generateHmacSignatureForFiles(string $method, string $endpoint, array $data, array $files, ?string $timestamp = null): string
    {
        return $this->hmac($this->canonicalRequestForFiles($method, $endpoint, $data, $files), $timestamp);
    }

    private function hmac(string $canonicalRequest, ?string $timestamp): string
    {
        return hash_hmac('sha256', ($timestamp === null ? '' : $timestamp.'.').$canonicalRequest, $this->config['secret_key']);
    }

    protected function canonicalizeArrayForQuery(array $input): array
    {
        ksort($input);

        foreach ($input as $k => $v) {
            if (is_array($v)) {
                $input[$k] = $this->canonicalizeArrayForQuery($v);
            }
        }

        return $input;
    }

    protected function collectFileHashes(array $files): array
    {
        $hashes = [];

        foreach ($files as $file) {
            if ($file instanceof UploadedFile) {
                $hashes[] = hash_file('sha256', $file->getRealPath());
            } elseif (is_string($file) && file_exists($file)) {
                $hashes[] = hash_file('sha256', $file);
            }
        }

        return $hashes;
    }

    protected function handleResponse(Response $response): Response
    {
        if ($response->successful()) {
            return $response;
        }

        // Handle specific error types
        if ($response->status() === 401) {
            throw AuthenticationException::fromResponse($response);
        }

        if ($response->status() === 422) {
            throw ValidationException::fromResponse($response);
        }

        throw ProofAgeException::fromResponse($response);
    }
}
