<?php

namespace Lvntr\StarterKit\Domain\User\Actions;

use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Lvntr\StarterKit\Domain\DatatableImport\BaseCsvImportAction;
use Lvntr\StarterKit\Domain\Shared\Services\DefinitionService;

/**
 * Action: Create users from a CSV file, under the rules of the create form.
 *
 * The create action, the DTO and the role query are resolved by their App\ names
 * on purpose (aliased to the vendor classes unless the app ships its own copy):
 * the import must do what the form does, in an app that ejected them too.
 */
class ImportUsersAction extends BaseCsvImportAction
{
    private ?string $passwordHash = null;

    /**
     * `users.import` alone must not let anyone create users.
     */
    public function authorize(Authenticatable $user): bool
    {
        return $user instanceof Authorizable && $user->can('users.create');
    }

    public function columns(Authenticatable $user): array
    {
        return [
            ['key' => 'first_name', 'label' => 'validation.attributes.first_name', 'required' => true],
            ['key' => 'last_name', 'label' => 'validation.attributes.last_name', 'required' => true],
            ['key' => 'email', 'label' => 'validation.attributes.email', 'required' => true, 'distinct' => true],
            ['key' => 'role', 'label' => 'validation.attributes.role', 'required' => true, 'options' => $this->roleOptions($user)],
            ['key' => 'status', 'label' => 'validation.attributes.status', 'options' => array_column(app(DefinitionService::class)->get('userStatus'), 'label', 'value')],
        ];
    }

    /**
     * The rules of StoreUserRequest, except that a file may leave the status out
     * and holds no password.
     */
    public function rules(Authenticatable $user): array
    {
        return [
            'first_name' => ['required', 'string', 'max:255'],
            'last_name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users'],
            'role' => ['required', 'string', Rule::in(array_keys($this->roleOptions($user)))],
            'status' => ['nullable', 'string', Rule::in(['active', 'inactive', 'banned'])],
        ];
    }

    public function importRow(array $row, Authenticatable $user): void
    {
        // A password nobody knows: the user sets one through the reset link. One
        // hash for the whole file, as a bcrypt per row would take minutes; the
        // `hashed` cast of the model keeps a value that is already hashed.
        $this->passwordHash ??= Hash::make(Str::random(64));

        $dto = 'App\Domain\User\DTOs\UserDTO';

        app('App\Domain\User\Actions\CreateUserAction')->execute($dto::fromArray([
            'first_name' => $row['first_name'],
            'last_name' => $row['last_name'],
            'email' => $row['email'],
            'role' => $row['role'],
            'status' => $row['status'] ?? 'active',
            'password' => $this->passwordHash,
        ]));
    }

    /**
     * Roles this user may assign: the same query as the create form, so that an
     * import cannot hand out a role above the user's own.
     *
     * @return array<string, string> label by role name
     */
    private function roleOptions(Authenticatable $user): array
    {
        return array_column(app('App\Domain\Role\Queries\RoleSelectOptionsQuery')->get($user), 'label', 'value');
    }
}
