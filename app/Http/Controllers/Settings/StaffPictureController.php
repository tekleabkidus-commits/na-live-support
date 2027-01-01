<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Domain\Branding\Assets\StaffPictures;
use App\Domain\Branding\BrandingRefused;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;

/** A person's own picture, and a colleague's (R-D10-2). Everybody may have one, so no right is asked for. */
final class StaffPictureController extends SettingsScreens
{
    public function __construct(private readonly StaffPictures $pictures) {}

    public function mine(Request $request): JsonResponse
    {
        return new JsonResponse(['picture' => $this->pictures->of($this->person($request)->identifier())]);
    }

    public function put(Request $request): JsonResponse
    {
        $file = $request->file('file');
        try {
            if (! $file instanceof UploadedFile || ! $file->isValid()) {
                throw new BrandingRefused('asset_lost', status: 422);
            }

            return new JsonResponse(['picture' => $this->pictures->put($file, $this->person($request))], 201);
        } catch (BrandingRefused $refused) {
            return $this->refused($refused->reason, $refused->sentence(), status: $refused->status);
        }
    }

    public function remove(Request $request): JsonResponse
    {
        if (! $this->pictures->remove($this->person($request))) {
            $this->nothingChanged($request);
        }

        return new JsonResponse(['picture' => null]);
    }

    public function show(string $id): Response
    {
        $picture = $this->pictures->read($id);
        abort_if($picture === null, 404);

        return new Response($picture['bytes'], 200, [
            'Content-Type' => $picture['mime'], 'Cache-Control' => 'private, max-age=31536000, immutable', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
