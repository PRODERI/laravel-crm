<?php

namespace Addons\WhatsApp\Http\Controllers;

use Addons\WhatsApp\Repositories\WhatsAppConversationRepository;
use Addons\WhatsApp\Repositories\WhatsAppMessageRepository;
use Addons\WhatsApp\Repositories\WhatsAppSettingRepository;
use Addons\WhatsApp\Events\WhatsAppMessageReceived;
use Addons\WhatsApp\Mail\SessionDisconnected;
use Addons\WhatsApp\Services\WhatsAppLeadCreator;
use Addons\WhatsApp\Services\WhatsAppWebhookSignature;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Webkul\Admin\Http\Controllers\Controller;
use Webkul\User\Repositories\UserRepository;

/**
 * Receives events pushed by the baileys-whatsapp-service microservice (a
 * separate repo — see its README for the full payload contract). One Krayin
 * installation only ever hears about its own session (PRODERI or ACOFICUM),
 * since each has its own `webhookUrl`/`webhookSecret` configured on the
 * microservice side.
 */
class WebhookController extends Controller
{
    /**
     * Mirrors the `type` enum on `whatsapp_messages`. Baileys can grow new
     * `messageType` values (reactions, revokes, edits), and writing one
     * straight into the enum throws — which the microservice reads as a 5xx,
     * burns its four retries against, and then drops the message for good.
     * An unknown type is worth storing as `received` and reviewing in the
     * log; it is not worth losing the customer's text over.
     */
    protected const MESSAGE_TYPES = ['received', 'sent_api', 'echo'];

    public function __construct(
        protected WhatsAppSettingRepository $whatsAppSettingRepository,
        protected WhatsAppMessageRepository $whatsAppMessageRepository,
        protected WhatsAppConversationRepository $whatsAppConversationRepository,
        protected WhatsAppLeadCreator $whatsAppLeadCreator,
    ) {}

    public function handle(Request $request): Response
    {
        $settings = $this->whatsAppSettingRepository->getSettings();

        if (! $settings->enabled || empty($settings->webhook_secret)) {
            abort(404);
        }

        if (! WhatsAppWebhookSignature::verify($request->getContent(), (string) $request->header('X-Webhook-Signature'), $settings->webhook_secret)) {
            Log::warning('WhatsApp webhook rejected: signature mismatch.');

            abort(403);
        }

        $payload = $request->json()->all();

        $this->warnOnForeignSession($settings, $payload);

        match ($payload['type'] ?? null) {
            'message' => $this->handleMessage($payload),
            'session.connected' => $this->whatsAppSettingRepository->updateConnectionStatus('connected', $payload['number'] ?? null),
            'session.disconnected' => $this->handleDisconnection(),
            default => Log::info('WhatsApp webhook: unhandled event type', ['type' => $payload['type'] ?? null]),
        };

        return response()->noContent();
    }

    /**
     * Warns when an event names a session other than this installation's.
     *
     * Baileys is shared between PRODERI and ACOFICUM, and the only thing
     * keeping one installation from accepting the other's events is that each
     * was given a different `webhookSecret` on the microservice side — an
     * operational promise, not something this code checks.
     *
     * Deliberately only a warning. Rejecting on a mismatch would be the real
     * guard, but if `session_id` here ever disagreed with the microservice's
     * own id, it would silently stop every message and lead capture would die
     * with nothing looking broken. Let the log prove they agree first; then
     * this can become an `abort(403)`.
     */
    protected function warnOnForeignSession($settings, array $payload): void
    {
        $session = $payload['session'] ?? null;

        if (empty($settings->session_id) || empty($session)) {
            return;
        }

        if ($session !== $settings->session_id) {
            Log::warning('WhatsApp webhook: event belongs to another session.', [
                'payload_session'  => $session,
                'expected_session' => $settings->session_id,
                'event_type'       => $payload['type'] ?? null,
            ]);
        }
    }

    /**
     * A dropped session is the worst failure this addon has: messages stop
     * arriving, leads stop being captured, and nothing in the CRM looks
     * broken — the chat panel just sits there quietly. So it is logged at
     * error level and mailed to whoever owns lead capture.
     *
     * Only on an actual change of state: the microservice re-announces
     * `disconnected` on every reconnect attempt, and an alert that fires in
     * a loop is an alert people learn to ignore.
     */
    protected function handleDisconnection(): void
    {
        $settings = $this->whatsAppSettingRepository->getSettings();

        $number = $settings->connected_number;

        if (! $this->whatsAppSettingRepository->updateConnectionStatus('disconnected')) {
            return;
        }

        Log::error('WhatsApp session disconnected.', ['number' => $number]);

        $owner = $settings->default_owner_id
            ? app(UserRepository::class)->find($settings->default_owner_id)
            : null;

        if (! $owner?->email) {
            return;
        }

        /**
         * Never let a mail problem turn the webhook into a 500: the
         * microservice would retry it, and the disconnection is already
         * recorded and logged by this point.
         */
        try {
            Mail::to($owner->email)->send(new SessionDisconnected($number));
        } catch (\Throwable $exception) {
            Log::warning('Could not send the WhatsApp disconnection alert.', [
                'error' => $exception->getMessage(),
            ]);
        }
    }

    /**
     * Record the message (deduped by `waMessageId`) and resolve/create the
     * Lead for this conversation — the passive lead-capture deliverable.
     * Every message type is recorded for a complete history, but only
     * `received`/`sent_api`/first-contact `echo` messages should ever
     * surface as if a customer wrote in; the CRM UI (2.3) is responsible for
     * rendering `echo` distinctly, this controller just stores the fact.
     */
    protected function handleMessage(array $payload): void
    {
        $waMessageId = $payload['waMessageId'] ?? null;
        $remoteJid = $payload['remoteJid'] ?? null;
        $number = $payload['number'] ?? null;

        if (empty($waMessageId) || empty($remoteJid) || empty($number)) {
            /**
             * Which fields are missing, not the payload: it carries `text` —
             * the customer's own message — and application logs are kept
             * longer and read more widely than the database this would
             * otherwise stay in.
             */
            Log::warning('WhatsApp webhook: message event missing required fields.', [
                'missing' => array_keys(array_filter([
                    'waMessageId' => empty($waMessageId),
                    'remoteJid'   => empty($remoteJid),
                    'number'      => empty($number),
                ])),
            ]);

            return;
        }

        if ($this->whatsAppMessageRepository->alreadyProcessed($waMessageId)) {
            return;
        }

        $type = $payload['messageType'] ?? 'received';

        if (! in_array($type, self::MESSAGE_TYPES, true)) {
            Log::warning('WhatsApp webhook: unknown messageType, stored as received.', [
                'wa_message_id' => $waMessageId,
                'message_type'  => $type,
            ]);

            $type = 'received';
        }

        /**
         * An `echo` is the agent's own message, sent from their phone instead
         * of the CRM. When one opens a brand-new conversation, sending it
         * through the assignment pool can put the thread on a desk that was
         * never part of it — the agent who wrote it is the one holding the
         * phone. The lead-capture owner is the closest stand-in the webhook
         * has for "whoever runs this number".
         */
        $forcedOwnerId = $type === 'echo'
            ? $this->whatsAppSettingRepository->getSettings()->default_owner_id
            : null;

        /**
         * Only from inbound messages: on `echo` and `sent_api` frames the
         * `pushName` belongs to this account, so trusting it there would
         * relabel every conversation with our own name.
         */
        $contactName = $type === 'received'
            ? $this->cleanPushName($payload['pushName'] ?? null)
            : null;

        $conversation = $this->whatsAppLeadCreator->resolveConversation($remoteJid, $number, $forcedOwnerId, $contactName);

        /**
         * The app timezone has to be explicit: `createFromTimestamp()` alone
         * returns a UTC instance, and since the column carries no timezone,
         * Eloquent later reads that wall clock back *as* app-timezone time —
         * shifting every received message by the app's UTC offset (5h30m
         * here, Krayin defaults `app.timezone` to Asia/Kolkata). Messages
         * sent from the CRM used `now()` and were correct, so inbound and
         * outbound drifted apart in the same thread.
         */
        $sentAt = isset($payload['timestamp'])
            ? Carbon::createFromTimestamp($payload['timestamp'], config('app.timezone'))
            : now();

        $message = $this->whatsAppMessageRepository->create([
            'conversation_id' => $conversation->id,
            'wa_message_id' => $waMessageId,
            'type' => $type,
            'body' => $payload['text'] ?? null,
            'media_type' => $payload['mediaType'] ?? null,
            'sent_at' => $sentAt,
        ]);

        $this->whatsAppConversationRepository->touchLastMessageAt($conversation->id, $sentAt);

        $this->whatsAppConversationRepository->recordMessage($conversation->id, $type, $sentAt);

        if ($conversation->lead_id) {
            $this->broadcastSafely($message, $conversation->lead_id);
        }
    }

    /**
     * `pushName` is whatever the contact typed into their own WhatsApp
     * profile, so it arrives as free text from outside and ends up in Lead
     * titles and Person names across the CRM. Blade and Vue escape it on the
     * way out; this only keeps it sane — one line, no control characters, and
     * short enough to sit in a list without pushing the layout around.
     */
    protected function cleanPushName(?string $pushName): ?string
    {
        if ($pushName === null) {
            return null;
        }

        $clean = preg_replace('/\s+/u', ' ', trim(preg_replace('/\p{C}+/u', '', $pushName)));

        if ($clean === '') {
            return null;
        }

        return mb_substr($clean, 0, 100);
    }

    /**
     * Live-updating the chat panel is a nice-to-have — a broadcasting
     * failure (e.g. Reverb unreachable) must never turn into a 500 on this
     * webhook, which would otherwise take down lead capture along with it.
     */
    protected function broadcastSafely($message, int $leadId): void
    {
        try {
            broadcast(new WhatsAppMessageReceived($message, $leadId));
        } catch (\Throwable $exception) {
            Log::warning('WhatsApp message broadcast failed; message was still stored.', [
                'message_id' => $message->id,
                'lead_id'    => $leadId,
                'error'      => $exception->getMessage(),
            ]);
        }
    }
}
