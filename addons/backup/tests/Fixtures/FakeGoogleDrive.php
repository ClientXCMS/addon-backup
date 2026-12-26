<?php

use Google\Client;
use GuzzleHttp\Client as HttpClient;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;

/** Answers the requests of the Google client from memory, two files a page. */
class FakeGoogleDrive
{
    public const CREDENTIALS = ['client_id' => 'saved-client-id', 'client_secret' => 'saved-client-secret', 'refresh_token' => 'saved-refresh-token'];

    private const FOLDER = 'application/vnd.google-apps.folder';

    /** @var array<string, array<string, mixed>> */
    public array $files = [];

    /** @var array<string, string> */
    public array $credentials = self::CREDENTIALS;

    /** @var list<string> */
    public array $requests = [];

    public bool $isReachable = true;

    /** @var array<string, string> the reason Google gives to refuse a request, by its method */
    public array $refused = [];

    /** @var array<string, array<string, mixed>> */
    private array $uploads = [];

    // Google may keep a part only of what it receives.
    public int $keptByRequest = PHP_INT_MAX;

    public static function install(): self
    {
        $drive = new self;
        app()->bind(Client::class, function ($app, array $parameters) use ($drive) {
            $client = new Client($parameters['config']);
            $client->setHttpClient(new HttpClient(['http_errors' => false, 'handler' => HandlerStack::create($drive)]));

            return $client;
        });

        return $drive;
    }

    public function folder(string $id, array $capabilities = ['canAddChildren' => true]): void
    {
        $this->files[$id] = ['id' => $id, 'name' => $id, 'mimeType' => self::FOLDER, 'parents' => ['shared'], 'trashed' => false, 'capabilities' => $capabilities];
    }

    public function file(string $folder, string $name, string $content): void
    {
        $id = 'file-'.count($this->files);
        $this->files[$id] = ['id' => $id, 'name' => $name, 'mimeType' => 'application/octet-stream', 'parents' => [$folder], 'trashed' => false, 'content' => $content];
    }

    /** @return array<string, string> the content of the files of a folder, by name */
    public function contents(string $folder): array
    {
        return array_column(array_filter($this->files, fn (array $file) => $file['parents'] === [$folder] && isset($file['content'])), 'content', 'name');
    }

    public function __invoke(RequestInterface $request): PromiseInterface
    {
        return $this->isReachable ? Create::promiseFor($this->answer($request)) : Create::rejectionFor(new ConnectException('no route', $request));
    }

    private function answer(RequestInterface $request): Response
    {
        $uri = $request->getUri();
        $path = $uri->getPath();
        parse_str($uri->getQuery(), $query);
        $method = $request->getMethod();
        $this->requests[] = $method.' '.$uri->getHost().$path;
        if ($uri->getHost() === 'oauth2.googleapis.com') {
            parse_str((string) $request->getBody(), $sent);
            $isKnown = array_intersect_key($sent, $this->credentials) == $this->credentials;

            return $isKnown ? $this->json(['access_token' => 'access', 'expires_in' => 3599]) : $this->json(['error' => 'invalid_grant'], 400);
        }
        if ($request->getHeaderLine('authorization') !== 'Bearer access') {
            return $this->error(401, 'authError');
        }
        if (isset($this->refused[$method])) {
            return $this->error(403, $this->refused[$method]);
        }
        if ($method === 'PUT') {
            return $this->receive($query['upload'], $request);
        }
        // Without this mention, Google answers that a file of a shared drive does not exist.
        if ($path !== '/drive/v3/files' && ($query['supportsAllDrives'] ?? null) !== 'true') {
            return $this->error(404, 'notFound');
        }
        if ($method === 'POST') {
            $file = json_decode((string) $request->getBody(), true) + ['parents' => ['root'], 'mimeType' => 'application/octet-stream', 'trashed' => false];
            $id = 'file-'.count($this->files).'-'.count($this->uploads);
            if (! str_starts_with($path, '/upload/')) {
                $this->files[$id] = ['id' => $id] + $file;

                return $this->json(['id' => $id]);
            }
            $this->uploads[$id] = ['id' => $id, 'content' => ''] + $file;

            return new Response(200, ['location' => 'https://www.googleapis.com/upload/drive/v3/files?upload='.$id]);
        }
        if ($path === '/drive/v3/files') {
            return $this->page($query);
        }
        $file = $this->files[basename($path)] ?? null;
        if ($file === null) {
            return $this->error(404, 'notFound');
        }
        if ($method === 'DELETE') {
            unset($this->files[$file['id']]);

            return new Response(204);
        }

        return ($query['alt'] ?? null) === 'media' ? new Response(200, [], $file['content']) : $this->json(array_diff_key($file, ['content' => 0]));
    }

    private function receive(string $id, RequestInterface $request): Response
    {
        preg_match('#^bytes (\d+)-(\d+)/(\d+)$#', $request->getHeaderLine('content-range'), $range);
        if ((int) $range[1] !== strlen($this->uploads[$id]['content'])) {
            return $this->error(400, 'unexpectedRange');
        }
        $this->uploads[$id]['content'] .= substr((string) $request->getBody(), 0, $this->keptByRequest);
        $received = strlen($this->uploads[$id]['content']);
        if ($received < (int) $range[3]) {
            return new Response(308, ['range' => 'bytes=0-'.($received - 1)]);
        }
        $this->files[$id] = $this->uploads[$id];

        return $this->json(['id' => $id]);
    }

    private function page(array $query): Response
    {
        // A quote or a backslash of a value follows a backslash.
        $value = "'((?:[^'\\\\]|\\\\['\\\\])+)'";
        $isAsked = preg_match("#^$value in parents(?: and name = $value and mimeType = $value)? and trashed = false$#", $query['q'], $asked);
        $asked = array_map(stripslashes(...), $asked);
        if (! $isAsked || [$query['includeItemsFromAllDrives'] ?? null, $query['supportsAllDrives'] ?? null] !== ['true', 'true']) {
            return $this->error(400, 'invalid');
        }
        $found = array_values(array_filter($this->files, fn (array $file) => $file['parents'] === [$asked[1]]
            && ! $file['trashed']
            && (! isset($asked[2]) || [$file['name'], $file['mimeType']] === [$asked[2], $asked[3]])));
        $from = (int) ($query['pageToken'] ?? 0);
        $files = array_map(fn (array $file) => ['id' => $file['id'], 'name' => $file['name'], 'size' => (string) strlen($file['content'] ?? '')], array_slice($found, $from, 2));

        return $this->json(['files' => $files] + ($from + 2 < count($found) ? ['nextPageToken' => (string) ($from + 2)] : []));
    }

    private function json(array $body, int $status = 200): Response
    {
        return new Response($status, ['content-type' => 'application/json'], json_encode($body));
    }

    private function error(int $status, string $reason): Response
    {
        return $this->json(['error' => ['code' => $status, 'message' => '<b>'.$reason.'</b>', 'errors' => [['reason' => $reason]]]], $status);
    }
}
