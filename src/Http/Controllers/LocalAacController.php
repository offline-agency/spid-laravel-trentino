<?php

declare(strict_types=1);

namespace OfflineAgency\SpidLaravelTrentino\Http\Controllers;

use Illuminate\Contracts\View\Factory as ViewFactory;
use Illuminate\Contracts\View\View as ViewContract;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Redirect;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\Validator;
use LogicException;
use OfflineAgency\SpidLaravelTrentino\LocalSimulator\LocalAacClient;

/**
 * Local stand-in for the AAC Trentino authorization page. Its routes exist
 * only while the local simulator is active (see SpidTrentinoServiceProvider);
 * it never talks to a real identity provider.
 */
class LocalAacController extends Controller
{
    /** Existing users listed on the simulator page. */
    public const int USERS_LIMIT = 50;

    public function show(Request $request, ViewFactory $views): ViewContract
    {
        $data = Validator::make($request->query(), [
            'state' => ['required', 'string', 'max:100'],
        ])->validate();

        return $views->make('spid-laravel-trentino::local-aac', [
            'state' => $data['state'],
            'users' => $this->users(),
        ]);
    }

    public function respond(Request $request): RedirectResponse
    {
        Validator::make($request->post(), [
            'state' => ['required', 'string', 'max:100'],
            'decision' => ['required', 'in:grant,deny'],
            'fiscal_code' => ['required_if:decision,grant', 'nullable', 'string', 'regex:/^[A-Za-z0-9]{16}$/'],
            'name' => ['required_if:decision,grant', 'nullable', 'string', 'max:255'],
            'surname' => ['nullable', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
        ])->validate();

        $state = $request->string('state')->toString();
        $callback = URL::route('spid.callback');

        if ($request->string('decision')->toString() === 'deny') {
            return Redirect::away($callback.'?'.http_build_query([
                'error' => 'access_denied',
                'error_description' => 'The user denied consent on the local simulator',
                'state' => $state,
            ]));
        }

        $code = LocalAacClient::issueCode($state, LocalAacClient::claims(
            $request->string('fiscal_code')->toString(),
            $request->string('name')->toString(),
            $request->string('surname')->toString(),
            $request->filled('email') ? $request->string('email')->toString() : null,
        ));

        return Redirect::away($callback.'?'.http_build_query(['code' => $code, 'state' => $state]));
    }

    /**
     * Users of the configured model that have a fiscal code. Role names are
     * listed only when the model has a "roles" relation.
     *
     * @return list<array{fiscal_code: string, name: string, surname: string, email: string, roles: ?string}>
     */
    private function users(): array
    {
        $userModel = Config::string('auth.providers.users.model');

        if (! is_a($userModel, Model::class, true)) {
            throw new LogicException("The user model [{$userModel}] must be an Eloquent model.");
        }

        $query = $userModel::query()
            ->whereNotNull('fiscal_code')
            ->orderBy('surname')
            ->orderBy('name')
            ->limit(self::USERS_LIMIT);

        $hasRoles = method_exists($query->getModel(), 'roles');

        if ($hasRoles) {
            $query->with('roles');
        }

        return array_values($query->get()->map(fn (Model $user): array => [
            'fiscal_code' => self::attribute($user, 'fiscal_code'),
            'name' => self::attribute($user, 'name'),
            'surname' => self::attribute($user, 'surname'),
            'email' => self::attribute($user, 'email'),
            'roles' => $hasRoles ? self::roleNames($user) : null,
        ])->all());
    }

    private static function attribute(Model $model, string $key): string
    {
        $value = $model->getAttribute($key);

        return is_scalar($value) ? (string) $value : '';
    }

    private static function roleNames(Model $user): string
    {
        $roles = $user->getRelationValue('roles');

        return $roles instanceof Collection
            ? $roles->map(fn (Model $role): string => self::attribute($role, 'name'))->filter()->implode(', ')
            : '';
    }
}
