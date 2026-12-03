<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\AuditLogger;
use App\Services\SystemSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Matrix, "Modify system settings": platform administrators only. */
class SystemSettingsController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        abort_unless($request->user()->isPlatformAdmin(), 403);

        return response()->json(['data' => SystemSettings::all()]);
    }

    public function update(Request $request, AuditLogger $audit): JsonResponse
    {
        abort_unless($request->user()->isPlatformAdmin(), 403);
        $data = $request->validate(SystemSettings::rules());
        $unknown = array_diff(array_keys($data['settings']), array_keys(SystemSettings::DEFINITIONS));
        abort_if($unknown !== [], 422, 'Unknown setting: '.implode(', ', $unknown).'.');

        $changes = SystemSettings::save($data['settings'], $request->user()->id);
        if ($changes !== []) {
            $audit->record($request->user(), 'system_settings.updated', null, ['changes' => $changes], $request);
        }

        return response()->json(['message' => 'Settings saved.', 'data' => SystemSettings::all()]);
    }
}
