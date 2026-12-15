<?php

namespace App\Http\Controllers\Api\Application\Users;

use App\Data\Api\Application\UserData;
use App\Exceptions\Model\DataValidationException;
use App\Http\Controllers\Api\Application\ApplicationApiController;
use App\Http\Requests\Api\Application\Users\AssignUserRolesRequest;
use App\Http\Requests\Api\Application\Users\DeleteUserRequest;
use App\Http\Requests\Api\Application\Users\GetUsersRequest;
use App\Http\Requests\Api\Application\Users\StoreUserRequest;
use App\Http\Requests\Api\Application\Users\UpdateUserRequest;
use App\Models\Role;
use App\Models\Server;
use App\Models\User;
use App\Services\Users\UserCreationService;
use App\Services\Users\UserUpdateService;
use Dedoc\Scramble\Attributes\Group;
use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Collection;
use Spatie\QueryBuilder\QueryBuilder;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

#[Group('User', weight: 0)]
class UserController extends ApplicationApiController
{
    /**
     * UserController constructor.
     */
    public function __construct(
        private UserCreationService $creationService,
        private UserUpdateService $updateService
    ) {
        parent::__construct();
    }

    /**
     * List users
     *
     * Handle request to list all users on the panel. Returns a JSON-API representation
     * of a collection of users including any defined relations passed in
     * the request.
     *
     * @return array<array-key, mixed>
     */
    public function index(GetUsersRequest $request): array
    {
        $includes = $this->readableIncludes(['servers' => Server::RESOURCE_NAME, 'roles' => Role::RESOURCE_NAME]);

        // UserData reads the roles to report root_admin.
        $users = QueryBuilder::for(User::query()->with(['roles', ...$includes]))
            ->allowedFilters('email', 'uuid', 'username', 'external_id')
            ->allowedSorts('id', 'uuid')
            ->paginate($request->query('per_page') ?? 50);

        if (in_array('servers', $includes)) {
            Server::loadVariables($users->getCollection()->pluck('servers')->collapse());
        }

        return $this->response->collection($users)
            ->transformWith(UserData::class)
            ->toArray();
    }

    /**
     * View user
     *
     * Handle a request to view a single user. Includes any relations that
     * were defined in the request.
     *
     * @return array<array-key, mixed>
     */
    public function view(GetUsersRequest $request, User $user): array
    {
        return $this->response->item($user)
            ->transformWith(UserData::class)
            ->toArray();
    }

    /**
     * Update user
     *
     * Update an existing user on the system and return the response. Returns the
     * updated user model response on success. Supports handling of token revocation
     * errors when switching a user from an admin to a normal user.
     *
     * Revocation errors are returned under the 'revocation_errors' key in the response
     * meta. If there are no errors this is an empty array.
     *
     * @return array<array-key, mixed>
     *
     * @throws DataValidationException
     */
    public function update(UpdateUserRequest $request, User $user): array
    {
        $this->updateService->setUserLevel(User::USER_LEVEL_ADMIN);
        $user = $this->updateService->handle($user, $request->validated());

        $response = $this->response->item($user)
            ->transformWith(UserData::class);

        return $response->toArray();
    }

    /**
     * Assign role to user
     *
     * Assign roles to a user.
     *
     * @return array<array-key, mixed>
     */
    public function assignRoles(AssignUserRolesRequest $request, User $user): array
    {
        throw_if(
            collect($request->input('roles'))->map(fn ($role) => (int) $role)->contains(Role::getRootAdmin()->id),
            new AccessDeniedHttpException('The root admin role cannot be assigned via the application API.')
        );

        $roles = Role::whereKey($request->input('roles'))->get();
        $this->denyIfRolesExceedOwnAccess($request, $user->roles->merge($roles));

        $user->assignRole($roles);

        $response = $this->response->item($user)
            ->transformWith(UserData::class);

        return $response->toArray();
    }

    /**
     * Unassign role from user
     *
     * Removes roles from a user.
     *
     * @return array<array-key, mixed>
     */
    public function removeRoles(AssignUserRolesRequest $request, User $user): array
    {
        $roles = Role::whereKey($request->input('roles'))->get();
        // Taking away a role can lift a node limit
        $this->denyIfRolesExceedOwnAccess($request, $user->roles->diff($roles));

        foreach ($roles as $role) {
            $user->removeRole($role);
        }

        $response = $this->response->item($user)
            ->transformWith(UserData::class);

        return $response->toArray();
    }

    /** @param  Collection<int, Role>  $roles  every role the user would hold afterwards */
    private function denyIfRolesExceedOwnAccess(AssignUserRolesRequest $request, Collection $roles): void
    {
        throw_unless(
            $request->user()->canGrantRoles($roles),
            new AccessDeniedHttpException('You cannot give a user more access than you have yourself.')
        );
    }

    /**
     * Create user
     *
     * Store a new user on the system. Returns the created user and an HTTP/201
     * header on successful creation.
     *
     * @throws Exception
     * @throws DataValidationException
     */
    public function store(StoreUserRequest $request): JsonResponse
    {
        $user = $this->creationService->handle($request->validated());

        return $this->response->item($user)
            ->transformWith(UserData::class)
            ->addMeta([
                'resource' => route('api.application.users.view', [
                    'user' => $user->id,
                ]),
            ])
            ->respond(201);
    }

    /**
     * Delete user
     *
     * Handle a request to delete a user from the Panel. Returns a HTTP/204 response on successful deletion.
     */
    public function delete(DeleteUserRequest $request, User $user): JsonResponse
    {
        $user->delete();

        return new JsonResponse([], JsonResponse::HTTP_NO_CONTENT);
    }
}
