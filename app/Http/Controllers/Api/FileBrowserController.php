<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\ContainerShellUnavailableException;
use App\Http\Controllers\Controller;
use App\Models\Application;
use App\Models\Service;
use App\Services\ContainerFilesystemService;
use App\Support\ValidationPatterns;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use OpenApi\Attributes as OA;

class FileBrowserController extends Controller
{
    #[OA\Get(
        summary: 'List files',
        description: 'List files and directories inside a running resource container. Requires read ability and terminal access.',
        path: '/{resource_type}/{uuid}/files',
        operationId: 'list-resource-files',
        security: [['bearerAuth' => []]],
        tags: ['File Browser'],
        parameters: [
            new OA\Parameter(name: 'resource_type', in: 'path', required: true, schema: new OA\Schema(type: 'string', enum: ['applications', 'services', 'databases'])),
            new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'path', in: 'query', required: false, description: 'Directory path inside the container. Defaults to container working directory or /.', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'container', in: 'query', required: false, description: 'Container name for multi-container resources.', schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Directory listing.'),
            new OA\Response(response: 401, ref: '#/components/responses/401'),
            new OA\Response(response: 403, description: 'Forbidden.'),
            new OA\Response(response: 404, ref: '#/components/responses/404'),
        ],
    )]
    public function index(Request $request): JsonResponse
    {
        [$resource, $error] = $this->prepare($request, 'view');
        if ($error) {
            return $error;
        }

        [$service, $container, $path, $error] = $this->resolveService($request, $resource);
        if ($error) {
            return $error;
        }

        try {
            $entries = $this->listEntries($this->serverOf($resource), $container, $path);
        } catch (\Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 400);
        }

        return response()->json([
            'container' => $container,
            'path' => $path,
            'entries' => $entries,
        ]);
    }

    #[OA\Get(
        summary: 'Get file content',
        description: 'Read a text file from a running resource container. Requires read:sensitive ability and terminal access.',
        path: '/{resource_type}/{uuid}/files/content',
        operationId: 'get-resource-file-content',
        security: [['bearerAuth' => []]],
        tags: ['File Browser'],
        parameters: [
            new OA\Parameter(name: 'resource_type', in: 'path', required: true, schema: new OA\Schema(type: 'string', enum: ['applications', 'services', 'databases'])),
            new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'path', in: 'query', required: true, description: 'File path inside the container.', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'container', in: 'query', required: false, description: 'Container name for multi-container resources.', schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'File content.'),
            new OA\Response(response: 401, ref: '#/components/responses/401'),
            new OA\Response(response: 403, description: 'Forbidden.'),
            new OA\Response(response: 404, ref: '#/components/responses/404'),
        ],
    )]
    public function content(Request $request): JsonResponse
    {
        [$resource, $error] = $this->prepare($request, 'view');
        if ($error) {
            return $error;
        }

        $path = $request->query('path');
        if (! is_string($path) || $path === '') {
            return response()->json(['message' => 'Path is required.'], 422);
        }

        [$service, $container, , $error] = $this->resolveService($request, $resource, $path, false);
        if ($error) {
            return $error;
        }

        try {
            $content = $service->read($path);
        } catch (\Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 400);
        }

        return response()->json([
            'container' => $container,
            'path' => $path,
            'content' => $content,
        ]);
    }

    #[OA\Put(
        summary: 'Write file content',
        description: 'Create or overwrite a text file in a running resource container. Requires write ability and terminal access.',
        path: '/{resource_type}/{uuid}/files/content',
        operationId: 'write-resource-file-content',
        security: [['bearerAuth' => []]],
        tags: ['File Browser'],
        parameters: [
            new OA\Parameter(name: 'resource_type', in: 'path', required: true, schema: new OA\Schema(type: 'string', enum: ['applications', 'services', 'databases'])),
            new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['path', 'content'],
                properties: [
                    new OA\Property(property: 'path', type: 'string'),
                    new OA\Property(property: 'content', type: 'string'),
                    new OA\Property(property: 'container', type: 'string', nullable: true),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'File written.'),
            new OA\Response(response: 401, ref: '#/components/responses/401'),
            new OA\Response(response: 403, description: 'Forbidden.'),
            new OA\Response(response: 404, ref: '#/components/responses/404'),
        ],
    )]
    public function updateContent(Request $request): JsonResponse
    {
        [$resource, $error] = $this->prepare($request, 'update');
        if ($error) {
            return $error;
        }

        $body = $request->json()->all();
        $path = $body['path'] ?? null;
        $content = $body['content'] ?? null;
        if (! is_string($path) || $path === '' || ! is_string($content)) {
            return response()->json(['message' => 'path and content are required.'], 422);
        }

        [$service, $container, , $error] = $this->resolveService($request, $resource, $path, false, $body['container'] ?? $request->query('container'));
        if ($error) {
            return $error;
        }

        try {
            $service->write($path, $content);
        } catch (\Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 400);
        }

        return response()->json(['container' => $container, 'path' => $path, 'saved' => true]);
    }

    #[OA\Post(
        summary: 'Create directory',
        description: 'Create a directory inside a running resource container. Requires write ability and terminal access.',
        path: '/{resource_type}/{uuid}/files/directory',
        operationId: 'create-resource-directory',
        security: [['bearerAuth' => []]],
        tags: ['File Browser'],
        parameters: [
            new OA\Parameter(name: 'resource_type', in: 'path', required: true, schema: new OA\Schema(type: 'string', enum: ['applications', 'services', 'databases'])),
            new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['path'],
                properties: [
                    new OA\Property(property: 'path', type: 'string'),
                    new OA\Property(property: 'container', type: 'string', nullable: true),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Directory created.'),
            new OA\Response(response: 401, ref: '#/components/responses/401'),
            new OA\Response(response: 403, description: 'Forbidden.'),
            new OA\Response(response: 404, ref: '#/components/responses/404'),
        ],
    )]
    public function createDirectory(Request $request): JsonResponse
    {
        [$resource, $error] = $this->prepare($request, 'update');
        if ($error) {
            return $error;
        }

        $body = $request->json()->all();
        $path = $body['path'] ?? null;
        if (! is_string($path) || $path === '') {
            return response()->json(['message' => 'path is required.'], 422);
        }

        [$service, $container, , $error] = $this->resolveService($request, $resource, $path, false, $body['container'] ?? $request->query('container'));
        if ($error) {
            return $error;
        }

        try {
            $service->makeDirectory($path);
        } catch (\Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 400);
        }

        return response()->json(['container' => $container, 'path' => $path, 'created' => true]);
    }

    #[OA\Post(
        summary: 'Create file',
        description: 'Create an empty file inside a running resource container. Requires write ability and terminal access.',
        path: '/{resource_type}/{uuid}/files/file',
        operationId: 'create-resource-file',
        security: [['bearerAuth' => []]],
        tags: ['File Browser'],
        parameters: [
            new OA\Parameter(name: 'resource_type', in: 'path', required: true, schema: new OA\Schema(type: 'string', enum: ['applications', 'services', 'databases'])),
            new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['path'],
                properties: [
                    new OA\Property(property: 'path', type: 'string'),
                    new OA\Property(property: 'container', type: 'string', nullable: true),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'File created.'),
            new OA\Response(response: 401, ref: '#/components/responses/401'),
            new OA\Response(response: 403, description: 'Forbidden.'),
            new OA\Response(response: 404, ref: '#/components/responses/404'),
        ],
    )]
    public function createFile(Request $request): JsonResponse
    {
        [$resource, $error] = $this->prepare($request, 'update');
        if ($error) {
            return $error;
        }

        $body = $request->json()->all();
        $path = $body['path'] ?? null;
        if (! is_string($path) || $path === '') {
            return response()->json(['message' => 'path is required.'], 422);
        }

        [$service, $container, , $error] = $this->resolveService($request, $resource, $path, false, $body['container'] ?? $request->query('container'));
        if ($error) {
            return $error;
        }

        try {
            $service->createFile($path);
        } catch (\Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 400);
        }

        return response()->json(['container' => $container, 'path' => $path, 'created' => true]);
    }

    #[OA\Delete(
        summary: 'Delete file or directory',
        description: 'Delete a file or directory inside a running resource container. Requires delete ability and terminal access.',
        path: '/{resource_type}/{uuid}/files',
        operationId: 'delete-resource-file',
        security: [['bearerAuth' => []]],
        tags: ['File Browser'],
        parameters: [
            new OA\Parameter(name: 'resource_type', in: 'path', required: true, schema: new OA\Schema(type: 'string', enum: ['applications', 'services', 'databases'])),
            new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'path', in: 'query', required: true, description: 'File or directory path to delete.', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'container', in: 'query', required: false, description: 'Container name for multi-container resources.', schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Deleted.'),
            new OA\Response(response: 401, ref: '#/components/responses/401'),
            new OA\Response(response: 403, description: 'Forbidden.'),
            new OA\Response(response: 404, ref: '#/components/responses/404'),
        ],
    )]
    public function destroy(Request $request): JsonResponse
    {
        [$resource, $error] = $this->prepare($request, 'update');
        if ($error) {
            return $error;
        }

        $path = $request->query('path');
        if (! is_string($path) || $path === '') {
            return response()->json(['message' => 'Path is required.'], 422);
        }

        [$service, $container, , $error] = $this->resolveService($request, $resource, $path, false);
        if ($error) {
            return $error;
        }

        try {
            $service->delete($path);
        } catch (\Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 400);
        }

        return response()->json(['container' => $container, 'path' => $path, 'deleted' => true]);
    }

    /**
     * @return array{0: Model|null, 1: JsonResponse|null}
     */
    private function prepare(Request $request, string $ability): array
    {
        $resource = $this->findResource($request, $ability);
        if ($resource instanceof JsonResponse) {
            return [null, $resource];
        }

        try {
            $this->authorize('canAccessTerminal');
        } catch (\Throwable) {
            return [null, response()->json(['message' => 'Forbidden.'], 403)];
        }

        if (! (bool) $resource->isRunning()) {
            return [null, response()->json(['message' => 'Container is not running.'], 400)];
        }

        return [$resource, null];
    }

    private function findResource(Request $request, string $ability): Model|JsonResponse
    {
        $teamId = getTeamIdFromToken();
        if (is_null($teamId)) {
            return invalidTokenResponse();
        }

        $uuid = (string) $request->route('uuid');
        $type = (string) $request->route('resource_type');
        [$resource, $name] = match ($type) {
            'applications' => [Application::ownedByCurrentTeamAPI($teamId)->where('uuid', $uuid)->first(), 'Application'],
            'services' => [Service::whereRelation('environment.project.team', 'id', $teamId)->where('uuid', $uuid)->first(), 'Service'],
            default => [queryDatabaseByUuidWithinTeam($uuid, (string) $teamId), 'Database'],
        };
        if ($resource === null) {
            return response()->json(['message' => "{$name} not found."], 404);
        }

        $this->authorize($ability, $resource);

        return $resource;
    }

    /**
     * @return array{0: ContainerFilesystemService|null, 1: string|null, 2: string|null, 3: JsonResponse|null}
     */
    private function resolveService(Request $request, Model $resource, ?string $path = null, bool $resolveDefaultPath = true, mixed $requestedContainer = null): array
    {
        $requestedContainer = $requestedContainer ?? $request->query('container');
        $container = $this->resolveContainer($resource, is_string($requestedContainer) ? $requestedContainer : null);
        if ($container === null) {
            return [null, null, null, response()->json(['message' => 'No container available.'], 400)];
        }

        $service = new ContainerFilesystemService($this->serverOf($resource), $container, false);

        if ($resolveDefaultPath && (! is_string($path) || $path === '')) {
            $path = $service->defaultRoot();
        }

        return [$service, $container, $path, null];
    }

    private function listEntries(\App\Models\Server $server, string $container, string $path): array
    {
        $service = new ContainerFilesystemService($server, $container, false);
        try {
            $entries = $service->list($path);
        } catch (ContainerShellUnavailableException) {
            $entries = (new ContainerFilesystemService($server, $container, true))->list($path);
        }

        return collect($entries)->map(fn ($entry) => [
            'name' => $entry->name,
            'type' => $entry->type,
            'size' => $entry->size,
            'modified' => $entry->modified,
            'permissions' => $entry->permissions,
            'owner' => $entry->owner,
            'group' => $entry->group,
        ])->values()->all();
    }

    private function resolveContainer(Model $resource, ?string $requested): ?string
    {
        $containers = $this->resolveContainers($resource);
        if ($requested && in_array($requested, $containers, true)) {
            return $requested;
        }

        return $containers[0] ?? null;
    }

    /**
     * @return array<int, string>
     */
    private function resolveContainers(Model $resource): array
    {
        $type = $this->resolveType($resource);

        if ($type === 'service') {
            $names = [];
            $resource->applications()->get()->each(function ($application) use (&$names, $resource) {
                if ($application->isRunning()) {
                    $names[] = $application->name.'-'.$resource->uuid;
                }
            });
            $resource->databases()->get()->each(function ($database) use (&$names, $resource) {
                if ($database->isRunning()) {
                    $names[] = $database->name.'-'.$resource->uuid;
                }
            });

            return array_values(array_filter($names, [ValidationPatterns::class, 'isValidContainerName']));
        }

        if ($type === 'application') {
            $server = $this->serverOf($resource);
            $names = getCurrentApplicationContainerStatus($server, $resource, includePullrequests: false)
                ->filter(fn ($c) => data_get($c, 'State') === 'running')
                ->map(fn ($c) => data_get($c, 'Names'))
                ->filter()
                ->values()
                ->all();

            return array_values(array_filter($names, [ValidationPatterns::class, 'isValidContainerName']));
        }

        $name = $resource->uuid;

        return ValidationPatterns::isValidContainerName($name) ? [$name] : [];
    }

    private function resolveType(Model $resource): string
    {
        return match (true) {
            $resource instanceof Application => 'application',
            $resource instanceof Service => 'service',
            default => 'database',
        };
    }

    private function serverOf(Model $resource): \App\Models\Server
    {
        return match (true) {
            $resource instanceof Service => $resource->server,
            default => $resource->destination->server,
        };
    }
}
