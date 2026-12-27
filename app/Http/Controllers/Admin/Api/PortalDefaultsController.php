<?php

namespace App\Http\Controllers\Admin\Api;

use App\Http\Controllers\Controller;
use App\Services\Messaging\OutboundMail;
use App\Services\Platform\PortalDefaults;
use App\Services\Platform\PortalSender;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class PortalDefaultsController extends Controller
{
    public function show(): JsonResponse
    {
        Gate::authorize('manage-platform-settings');

        return response()->json(['data' => PortalDefaults::all()]);
    }

    public function sender(): JsonResponse
    {
        Gate::authorize('manage-platform-settings');

        return response()->json(['data' => ['name' => PortalSender::name(), 'address' => PortalSender::address(), 'live' => OutboundMail::isLive()]]);
    }

    public function saveSender(Request $request, PortalSender $sender): JsonResponse
    {
        Gate::authorize('manage-platform-settings');
        $data = $request->validate(['name' => ['required', 'string', 'max:120', 'not_regex:/[\r\n]/'], 'address' => ['nullable', 'string', 'max:300']]);
        $sender->save($request->user(), $data['name'], $data['address'] ?? null);

        return $this->sender();
    }

    public function update(Request $request, PortalDefaults $defaults): JsonResponse
    {
        Gate::authorize('manage-platform-settings');
        // Keys contain dots, which the validator would read as nesting.
        $names = array_map(fn (string $key) => str_replace('.', '_', $key), array_keys(PortalDefaults::FIELDS));
        $rules = array_combine($names, array_map(fn (array $field) => ['required', 'integer', "between:$field[1],$field[2]"], PortalDefaults::FIELDS));
        $rules['keyword_cadence_daily_above'][] = 'gte:keyword_cadence_weekly_below';
        $data = $request->validate($rules);
        $defaults->save($request->user(), array_combine(array_keys(PortalDefaults::FIELDS), array_map(fn (string $name) => (int) $data[$name], $names)));

        return $this->show();
    }
}
