<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\MeResource;
use Illuminate\Http\Request;

class MeController extends Controller
{
    /**
     * The signed-in user. Account checks (not authorized / inactive) and
     * Clerk id linking happen in the "clerk" guard before this runs.
     */
    public function __invoke(Request $request): MeResource
    {
        return new MeResource($request->user());
    }
}
