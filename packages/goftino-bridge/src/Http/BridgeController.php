<?php

namespace GoftinoBridge\Http;

use GoftinoBridge\Bridge;
use GoftinoBridge\BridgeException;
use GoftinoBridge\Models\BridgeChat;
use GoftinoBridge\Models\BridgeMessage;
use GoftinoBridge\Webhooks;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\StreamedResponse;

class BridgeController
{
    /** Shown in the browser. Everything else downloads: a customer's HTML or SVG must never run on this site. */
    private const INLINE = ['image/jpeg', 'image/png', 'image/webp', 'image/gif', 'audio/ogg', 'audio/mpeg', 'audio/mp4', 'video/mp4'];

    public function __construct(private readonly Bridge $bridge)
    {
    }

    public function goftino(Request $request, string $key): JsonResponse
    {
        abort_unless(Webhooks::valid('goftino', $key), 404);
        return $this->accept($this->bridge->receiveFromGoftino($request->json()->all()));
    }

    public function bot(Request $request, string $platform, string $key): JsonResponse
    {
        abort_unless(Webhooks::valid("bot-$platform", $key), 404);
        abort_unless(in_array($platform, ['telegram', 'bale'], true) && $this->bridge->bot($platform)->configured(), 404);
        // Telegram also sends back the token given to setWebhook. Bale has no such option.
        abort_if($platform === 'telegram' && !Webhooks::valid('telegram-header', $request->header('X-Telegram-Bot-Api-Secret-Token')), 404);
        return $this->accept($this->bridge->receiveFromBot($platform, $request->json()->all()));
    }

    public function file(string $token): StreamedResponse
    {
        $message = BridgeMessage::with('chat')->where('file_token', $token)->firstOrFail();
        try {
            $file = $this->bridge->bot($message->chat->platform)->download($message->payload['file_id']);
        } catch (BridgeException $e) {
            report($e);
            abort(502, 'File is not available right now.');
        }

        $mime = strtolower((string) ($message->payload['mime'] ?? ''));
        $inline = in_array($mime, self::INLINE, true);
        $name = str_replace(['/', '\\', '%'], '-', $message->payload['file_name'] ?? '') ?: "file-$message->id" . ($mime === 'image/jpeg' ? '.jpg' : ($mime === 'audio/ogg' ? '.ogg' : ''));
        $ascii = preg_replace('/[^\x20-\x7e]/', '_', $name);

        return response()->stream(function () use ($file) {
            $body = $file->toPsrResponse()->getBody();
            while (!$body->eof()) {
                echo $body->read(65536);
                flush();
            }
        }, 200, [
            'Content-Type' => $inline ? $mime : 'application/octet-stream',
            'Content-Disposition' => HeaderUtils::makeDisposition($inline ? 'inline' : 'attachment', $name, $ascii),
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; img-src 'self'; media-src 'self'; style-src 'unsafe-inline'; sandbox",
            'X-Robots-Tag' => 'noindex',
            'Referrer-Policy' => 'no-referrer',
            'Cache-Control' => 'private, max-age=3600',
        ]);
    }

    /** Answers first, sends after: a slow Goftino must not make the caller give up and disable the webhook. */
    private function accept(?BridgeChat $chat): JsonResponse
    {
        if ($chat) {
            $id = $chat->id;
            dispatch(fn () => app(Bridge::class)->deliver($id))->afterResponse();
        }
        return response()->json(['ok' => true]);
    }
}
