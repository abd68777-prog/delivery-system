<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Http\Requests\UpdateSettingsRequest;
use App\Http\Requests\UploadLogoRequest;
use App\Http\Resources\PublicSettingsResource;
use App\Http\Resources\SettingsResource;
use App\Services\SettingsService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;

/**
 * The settings screen (SRS §4.7, screen 12). Changes apply to new orders
 * only: each order keeps the fee and office share it was created with.
 */
class SettingsController extends Controller
{
    public function __construct(private readonly SettingsService $settings) {}

    public function show(): SettingsResource
    {
        Gate::authorize(Permission::SettingsManage->value);

        return new SettingsResource($this->settings);
    }

    public function update(UpdateSettingsRequest $request): SettingsResource
    {
        $this->settings->update($request->settings());

        return new SettingsResource($this->settings);
    }

    public function uploadLogo(UploadLogoRequest $request): SettingsResource
    {
        /** @var UploadedFile $logo */
        $logo = $request->file('logo');

        $this->settings->replaceLogo($logo);

        return new SettingsResource($this->settings);
    }

    /**
     * What both roles need for the daily work screens.
     */
    public function public(): PublicSettingsResource
    {
        return new PublicSettingsResource($this->settings);
    }
}
