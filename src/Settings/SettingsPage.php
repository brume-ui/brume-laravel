<?php

namespace Brume\Settings;

use Brume\Http\ErrorResponse;
use Brume\Uploads\UploadController;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * 系統管理 → 設定 (`brume.settings`, routes brume.settings.*), spec §5.4. brume.authorize has already checked the route:
 * view for the page, update for the save and the upload.
 */
class SettingsPage
{
    public function __construct(private SettingsForm $form) {}

    public function edit(Request $request): Response
    {
        return $this->form->build($request)->toResponse($request);
    }

    public function update(Request $request, SettingsSaver $saver): JsonResponse
    {
        try {
            $saver->save($this->form->build($request), $request);
        } catch (ValidationException $e) {
            return ErrorResponse::make($e->getMessage(), $e->status, $e->errors());
        }

        $url = route('brume.settings.edit', [], false);

        return response()->json([
            'id' => SettingsForm::ID,
            'feedback' => ['toast' => ['type' => 'success', 'message' => __('brume::settings.saved')], 'redirect' => $url],
            'urls' => ['edit' => $url],
        ]);
    }

    /** The temporary upload of a file field on the form, as on any Brume form. */
    public function upload(Request $request): JsonResponse
    {
        $form = $this->form->build($request);
        $form->initialize();

        try {
            return app(UploadController::class)->store($form, $request);
        } catch (ValidationException $e) {
            return ErrorResponse::make($e->getMessage(), $e->status, $e->errors());
        }
    }
}
