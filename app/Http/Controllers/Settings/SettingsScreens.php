<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Domain\Settings\SettingsPage;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Problem\ErrorCode;
use App\Support\Problem\ProblemDetails;
use App\Support\Rbac\PageCapabilities;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** What the pages of Doc 16 have in common: the person, the page's own texts and keys, one shape of refusal. */
abstract class SettingsScreens extends Controller
{
    /** @return array<string, mixed> */
    protected function base(Request $request, string $page, string $copy): array
    {
        return [
            'copy' => __($copy),
            'shell' => __('settings.shell'),
            'can' => app(PageCapabilities::class)->for($this->person($request), $page),
            'menu' => fn (): array => app(SettingsPage::class)->menu($this->person($request)),
        ];
    }

    protected function person(Request $request): User
    {
        /** @var User $user */
        $user = $request->user('staff');

        return $user;
    }

    /**
     * @param  array<string, mixed>  $rules
     * @return array<string, mixed>|JsonResponse
     */
    protected function read(Request $request, array $rules): array|JsonResponse
    {
        try {
            /** @var array<string, mixed> */
            return $request->validate($rules);
        } catch (ValidationException $e) {
            /** @var array<string, list<string>> $errors */
            $errors = $e->errors();

            return ProblemDetails::response(ErrorCode::ValidationFailed, 422, (string) __('settings.shell.check_input'), errors: $errors);
        }
    }

    /** @param array<string, mixed> $extra */
    protected function refused(string $code, string $detail, array $extra = [], int $status = 409): JsonResponse
    {
        return ProblemDetails::response(ErrorCode::ConfigurationRefused, $status, $detail, extra: ['refusal_code' => $code] + $extra);
    }

    /** The owning service changed nothing, so it wrote no audit entry either: said to the audit middleware (A-37). */
    protected function nothingChanged(Request $request): void
    {
        $request->attributes->set('audit.noop', true);
    }

    protected static function text(mixed $value): ?string
    {
        $text = is_string($value) ? trim($value) : '';

        return $text === '' ? null : $text;
    }
}
