<?php

namespace App\Http\Controllers;

use App\Enums\Permission;
use App\Enums\UserRole;
use App\Models\User;
use App\Support\Auth\UserAccountInput;
use App\Support\Auth\UserAccounts;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class UserController extends Controller
{
    private const array PUBLIC_COLUMNS = ['Id', 'User', 'Nik', 'FullName', 'Role', 'IsActive'];

    public function __construct(private readonly UserAccounts $accounts) {}

    public function index(Request $request): View|RedirectResponse
    {
        Gate::authorize('viewAny', User::class);

        $validator = Validator::make($request->query(), [
            'search' => ['nullable', 'string', 'max:100'],
            'role' => ['nullable', Rule::enum(UserRole::class)],
            'status' => ['nullable', Rule::in(['active', 'inactive'])],
        ]);
        if ($validator->fails()) {
            return redirect()->route('users.index')->withErrors($validator);
        }

        $filters = $validator->validated();
        $actor = $request->user('web');
        $query = User::query()->select(self::PUBLIC_COLUMNS);
        if (! $actor->can(Permission::ChangeUserRoles->value)) {
            $query->where('Role', UserRole::Staff->value);
        }
        if (isset($filters['search'])) {
            $pattern = '%'.strtr($filters['search'], ['[' => '[[]', '%' => '[%]', '_' => '[_]']).'%';
            $query->where(fn (Builder $group) => $group->where('User', 'like', $pattern)
                ->orWhere('FullName', 'like', $pattern)->orWhere('Nik', 'like', $pattern));
        }
        if (isset($filters['role'])) {
            $query->where('Role', $filters['role']);
        }
        if (isset($filters['status'])) {
            $query->where('IsActive', $filters['status'] === 'active');
        }

        return view('users.index', [
            'accounts' => $query->orderBy('FullName')->orderBy('Id')->paginate(15)->appends($filters),
            'filters' => $filters,
            'roles' => $this->creatableRoles($actor),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $input = $request->validateWithBag('createUser', UserAccountInput::identityRules() + [
            'role' => ['required', Rule::enum(UserRole::class)],
            'is_active' => ['required', 'boolean'],
            'password' => UserAccountInput::passwordRules(),
        ]);

        try {
            $this->accounts->create($request->user('web'), $input);
        } catch (ValidationException $exception) {
            throw $exception->errorBag('createUser');
        }

        return redirect()->route('users.index')->with('status', 'Pengguna berhasil ditambahkan.');
    }

    public function edit(Request $request, int $account): View
    {
        $target = $this->findPublicAccount($account);
        Gate::authorize('update', $target);

        return view('users.edit', [
            'account' => $target,
            'roles' => $this->creatableRoles($request->user('web')),
        ]);
    }

    public function update(Request $request, int $account): RedirectResponse
    {
        Gate::authorize('update', $this->findPublicAccount($account));
        $input = $request->validate(UserAccountInput::identityRules() + [
            'role' => ['sometimes', 'required', Rule::enum(UserRole::class)],
            'is_active' => ['required', 'boolean'],
        ]);

        $this->accounts->update($request->user('web'), $account, $input);

        return redirect()->route('users.edit', $account)->with('status', 'Data pengguna berhasil diperbarui.');
    }

    public function setStatus(Request $request, int $account): RedirectResponse
    {
        Gate::authorize('update', $this->findPublicAccount($account));
        $input = $request->validate(['is_active' => ['required', 'boolean']]);
        $this->accounts->setActive($request->user('web'), $account, (bool) $input['is_active']);

        return back()->with('status', 'Status akun berhasil diperbarui.');
    }

    public function resetPassword(Request $request, int $account): RedirectResponse
    {
        Gate::authorize('resetPassword', $this->findPublicAccount($account));
        $input = $request->validate(['password' => UserAccountInput::passwordRules()]);
        $this->accounts->resetPassword($request->user('web'), $account, $input['password']);

        return redirect()->route('users.edit', $account)->with('status', 'Password berhasil direset. Sesi lama pengguna akan ditolak.');
    }

    public function password(Request $request): View
    {
        $user = $request->user('web');
        Gate::authorize('viewProfile', $user);

        return view('auth.password');
    }

    public function changePassword(Request $request): RedirectResponse
    {
        $user = $request->user('web');
        Gate::authorize('changeOwnPassword', $user);

        $input = $request->validate([
            'current_password' => UserAccountInput::passwordRules(newPassword: false),
            'password' => UserAccountInput::passwordRules(),
        ]);
        $updated = $this->accounts->changeOwnPassword($user, $input['current_password'], $input['password']);

        $guard = Auth::guard('web');
        $guard->setUser($updated);
        $request->session()->regenerate(true);
        $request->session()->put('password_hash_web', $guard->hashPasswordForCookie($updated->getAuthPassword()));

        return redirect()->route('profile.password')->with('status', 'Password berhasil diubah.');
    }

    private function findPublicAccount(int $id): User
    {
        return User::query()->select(self::PUBLIC_COLUMNS)->findOrFail($id);
    }

    /** @return list<UserRole> */
    private function creatableRoles(User $actor): array
    {
        return array_values(array_filter(UserRole::cases(), fn (UserRole $role): bool => $actor->can('create', [User::class, $role])));
    }
}
