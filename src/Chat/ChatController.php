<?php

declare(strict_types=1);

namespace Hofmatic\AI\Chat;

use Hofmatic\AI\Client;
use Hofmatic\AI\Exceptions\ApiException;
use Hofmatic\AI\Exceptions\ProtocolException;
use Hofmatic\AI\Exceptions\TransportException;
use Hofmatic\AI\Registration\RegistrationRequired;
use Hofmatic\AI\Tools\ToolRejected;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

final class ChatController
{
    private function access(Request $request): ChatPermissions
    {
        abort_unless(config('hofmatic-ai.chat_enabled') && $request->user(), 403);
        $access = ChatPermissions::forUser($request->user());
        abort_unless($access->allows('chat'), 403);

        return $access;
    }

    public function page(Request $request): Response
    {
        $this->access($request);

        return response()->view('hofmatic-ai::page')->header('Cache-Control', 'private, no-store');
    }

    public function asset(string $file)
    {
        abort_unless(in_array($file, ['chat.js', 'chat.css'], true), 404);

        return response()->file(__DIR__.'/../../dist/'.$file, [
            'Content-Type' => ($file === 'chat.js' ? 'text/javascript' : 'text/css').'; charset=UTF-8',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function command(Request $request): JsonResponse
    {
        $access = $this->access($request);
        $input = $request->validate([
            'action' => 'required|in:open,refresh,send,cancel,resume,balance,steer,decide',
            'id' => 'nullable|uuid|required_if:action,refresh,cancel,resume,steer,decide',
            'revision' => 'nullable|integer|min:0|required_if:action,cancel,resume,steer,decide',
            'request_id' => 'required_unless:action,open,refresh,balance|uuid',
            'message' => 'required_if:action,send,steer|string|max:16000',
            'decision' => 'required_if:action,decide|string|max:100',
            'selection' => 'sometimes|array|list|max:1000', 'selection.*' => 'string|max:160|distinct',
            'files' => 'sometimes|array|list|max:10', 'files.*' => 'file|max:10240',
        ]);
        if (isset($input['revision'])) {
            $input['revision'] = (int) $input['revision'];
        }
        $action = $input['action'];
        if (! empty($input['files'])) {
            abort_unless(in_array($action, ['send', 'steer'], true) && $access->allows('upload'), 403);
        }
        try {
            if ($action === 'balance') {
                abort_unless($access->allows('balance'), 403);
                $balance = app(Client::class)->balance();
                $data = ['percentage' => $balance->weekRemainingPercent, 'tokens' => $balance->extraTokens,
                    'renews' => $balance->renewsAt?->format(DATE_ATOM)];
            } else {
                if ($action === 'decide') {
                    abort_unless($access->allows('decide'), 403);
                }
                $driver = app(ChatDriver::class);
                $data = $driver->handle($request->user(), $access, $input);
                $data['permissions'] = [
                    'balance' => $access->allows('balance'),
                    'upload' => $access->allows('upload') && ($data['permissions']['upload'] ?? true),
                    'decide' => $access->allows('decide') && ($data['permissions']['decide'] ?? true),
                ];
            }
        } catch (RegistrationRequired $error) {
            return response()->json(['message' => $error->getMessage()], 428)->header('Cache-Control', 'private, no-store');
        } catch (ToolRejected) {
            return response()->json(['message' => 'Het voorstel is niet meer geldig.'], 409);
        } catch (LockTimeoutException) {
            return response()->json(['message' => 'Gesprek wordt bijgewerkt. Probeer het zo opnieuw.'], 409);
        } catch (ApiException|ProtocolException|TransportException $error) {
            $status = $error instanceof ApiException && in_array($error->status, [403, 404, 409, 410, 422, 429], true) ? $error->status : 503;

            return response()->json(['message' => 'Deze stap kon niet worden verwerkt.'], $status);
        }

        return response()->json($data)->header('Cache-Control', 'private, no-store');
    }
}
