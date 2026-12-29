<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Middleware\AuthenticateConnectedApp;
use App\Models\Event;
use App\Services\ConnectedEventService;
use App\Services\ConnectService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/** What a connected app's server calls (docs/connected-apps.md). */
class ConnectedAppController extends Controller
{
    public function token(Request $request, ConnectService $connect): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:128'],
            'verifier' => ['required', 'string', 'max:128'],
        ]);

        $result = $connect->exchange($data['code'], $data['verifier']);
        abort_if($result === null, 422, 'That code is wrong, used or expired.');

        $band = $result['connection']->band;

        return response()->json([
            'token' => $result['token'],
            'band' => ['id' => $band->id, 'name' => $band->name],
        ]);
    }

    public function storeEvent(Request $request, ConnectedEventService $events, ConnectService $connect): JsonResponse
    {
        $data = $request->validate([
            'ref' => ['required', 'string', 'max:64'],
            'name' => ['required', 'string', 'max:255'],
            'type' => ['required', Rule::in(Event::TYPES)],
            'date' => ['required', 'date_format:Y-m-d'],
            'location' => ['nullable', 'string', 'max:255'],
            // The app's own page for it; a link anywhere else is ignored.
            'url' => ['nullable', 'string', 'max:2000'],
            // Left out: no upload link.
            'upload_link_days' => ['nullable', 'integer', 'min:1', 'max:365'],
        ]);

        $connection = AuthenticateConnectedApp::connection($request);
        $data['url'] = $connect->ownPage($connection->app, $data['url'] ?? null);
        $event = $events->findOrCreate($connection, $data);
        $invite = isset($data['upload_link_days'])
            ? $events->uploadLink($connection, $event, (int) $data['upload_link_days'])
            : null;

        return response()->json([
            'event' => ['id' => $event->id, 'name' => $event->name, 'url' => route('events.show', $event)],
            'upload' => $invite ? [
                'url' => route('contribute.show', $invite->token),
                'expires_at' => $invite->expires_at->toIso8601String(),
            ] : null,
        ]);
    }

    /** The app disconnecting itself. Its events and upload links stay. */
    public function destroy(Request $request): Response
    {
        AuthenticateConnectedApp::connection($request)->delete();

        return response()->noContent();
    }
}
