<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Domain\Settings\ChangeRefused;
use App\Domain\Settings\CompanyName;
use App\Domain\Settings\PendingChanges;
use App\Domain\Settings\Transfer\ConfigFile;
use App\Domain\Settings\Transfer\TransferRefused;
use App\Domain\Settings\Transfer\Transfers;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Doc 16 FR-13 (B6-S15): a configuration as a file, the list of what a file would change, and its result. */
final class TransferController extends SettingsScreens
{
    public function __construct(private readonly Transfers $transfers, private readonly PendingChanges $pending) {}

    public function page(Request $request, CompanyName $company): InertiaResponse
    {
        $last = $this->transfers->lastRun();

        return $this->shown($request, $company, [
            'summary' => $this->transfers->summary(),
            'recent' => $this->transfers->recent(),
            'list' => null,
            'last' => $last === null ? null : ['transfer' => $this->transfers->one($last), 'groups' => $this->transfers->lines($last)],
        ]);
    }

    public function list(Request $request, string $id, CompanyName $company): InertiaResponse
    {
        return $this->shown($request, $company, [
            'summary' => null, 'recent' => [], 'last' => null,
            'list' => ['transfer' => $this->known($id), 'groups' => $this->transfers->lines($id)],
        ]);
    }

    /** How far a run is; the page asks once a second. */
    public function state(string $id): JsonResponse
    {
        return new JsonResponse(['transfer' => $this->known($id)]);
    }

    public function export(Request $request): Response
    {
        $file = $this->transfers->export($this->person($request));

        return new Response($file['json'], 200, [
            'Content-Type' => 'application/json; charset=utf-8', 'Content-Disposition' => sprintf('attachment; filename="%s"', $file['name']), 'Cache-Control' => 'no-store',
        ]);
    }

    public function open(Request $request): JsonResponse
    {
        $file = $request->file('file');
        if (! $file instanceof UploadedFile || ! $file->isValid()) {
            return $this->said(new TransferRefused('unreadable'));
        }
        if ($file->getSize() > ConfigFile::MOST_BYTES) {
            return $this->said(new TransferRefused('size', ['limit' => intdiv(ConfigFile::MOST_BYTES, 1024 * 1024).' MB']));
        }
        try {
            return new JsonResponse(['id' => $this->transfers->open((string) $file->getContent(), $file->getClientOriginalName(), $this->person($request))]);
        } catch (TransferRefused $refused) {
            return $this->said($refused);
        }
    }

    public function apply(Request $request, string $id): JsonResponse
    {
        $this->known($id); // first: an import that is not there is not found, whatever was sent with it
        $input = $this->read($request, ['rows' => ['required', 'array', 'max:20000'], 'rows.*' => ['uuid']]);
        if ($input instanceof JsonResponse) {
            return $input;
        }
        /** @var array{rows: list<string>} $input */
        try {
            $state = $this->transfers->apply($id, $input['rows'], $this->person($request));
        } catch (TransferRefused $refused) {
            return $this->said($refused);
        } catch (ChangeRefused $refused) {
            return $this->refused($refused->reason, $refused->sentence());
        }

        return new JsonResponse(['state' => $state, 'transfer' => $this->transfers->one($id)]);
    }

    public function again(Request $request, string $id): JsonResponse
    {
        $this->known($id);
        $input = $this->read($request, ['row' => ['present', 'nullable', 'uuid']]);
        if ($input instanceof JsonResponse) {
            return $input;
        }
        try {
            $this->transfers->again($id, self::text($input['row']), $this->person($request));
        } catch (TransferRefused $refused) {
            return $this->said($refused);
        }

        return new JsonResponse(['transfer' => $this->transfers->one($id)]);
    }

    public function discard(string $id): JsonResponse
    {
        $this->known($id);
        try {
            $this->transfers->discard($id);
        } catch (TransferRefused $refused) {
            return $this->said($refused);
        }

        return new JsonResponse(['ok' => true]);
    }

    /** @return array<string, mixed> */
    private function known(string $id): array
    {
        try {
            return $this->transfers->one($id);
        } catch (TransferRefused) {
            throw new NotFoundHttpException;
        }
    }

    private function said(TransferRefused $refused): JsonResponse
    {
        return $this->refused($refused->reason, $refused->sentence(), status: $refused->reason === 'state' ? 409 : 422);
    }

    /** @param array<string, mixed> $props */
    private function shown(Request $request, CompanyName $company, array $props): InertiaResponse
    {
        return Inertia::render('Admin/Settings/Transfer', $this->base($request, 'Admin/Settings/Transfer', 'transfer') + $props + [
            'company' => $company->now(), 'fourEyes' => $this->pending->needed(), 'words' => ['pending' => __('settings.pending')],
            'pending' => $this->pending->waiting($this->person($request), ['config.import']),
        ]);
    }
}
