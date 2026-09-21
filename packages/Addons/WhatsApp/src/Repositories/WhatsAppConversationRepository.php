<?php

namespace Addons\WhatsApp\Repositories;

use Webkul\Core\Eloquent\Repository;

class WhatsAppConversationRepository extends Repository
{
    /**
     * Specify Model class name
     *
     * @return mixed
     */
    public function model()
    {
        return 'Addons\WhatsApp\Contracts\WhatsAppConversation';
    }

    /**
     * Find or create the conversation for a WhatsApp chat. `remote_jid` is
     * WhatsApp's own stable id for the chat, so this is the dedup key across
     * retried webhook deliveries — not the phone number, which is only
     * derived from it for lookups elsewhere (e.g. matching an existing Lead).
     */
    public function findOrCreateByRemoteJid(string $remoteJid, string $phoneNumber)
    {
        return $this->model->newQuery()->firstOrCreate(
            ['remote_jid' => $remoteJid],
            ['phone_number' => $phoneNumber]
        );
    }

    public function touchLastMessageAt(int $conversationId, \DateTimeInterface $sentAt): void
    {
        $this->model->newQuery()
            ->whereKey($conversationId)
            ->where(function ($query) use ($sentAt) {
                $query->whereNull('last_message_at')->orWhere('last_message_at', '<', $sentAt);
            })
            ->update(['last_message_at' => $sentAt]);
    }

    /**
     * Keeps the inbox columns in step with a message that was just stored.
     *
     * `echo` counts as outbound: it is the agent replying from their phone
     * instead of the CRM. Treating it as anything else would leave the
     * conversation showing as unanswered in the inbox while the customer
     * already has a reply — the fastest way to make agents stop trusting
     * the list.
     */
    public function recordMessage(int $conversationId, string $type, \DateTimeInterface $sentAt): void
    {
        $conversation = $this->model->newQuery()->find($conversationId);

        if (! $conversation) {
            return;
        }

        $isInbound = $type === 'received';
        $column = $isInbound ? 'last_inbound_at' : 'last_outbound_at';

        $updates = [];

        if (! $conversation->{$column} || $conversation->{$column} < $sentAt) {
            $updates[$column] = $sentAt;
        }

        /**
         * A customer writing again is what "closed" was hiding from — an
         * agent marking a conversation handled should not also silence the
         * next thing the customer says.
         */
        if ($isInbound && $conversation->closed_at) {
            $updates['closed_at'] = null;
        }

        /**
         * Set once and never recomputed: the first reply is a historical
         * fact, and later replies in the same conversation are not "first
         * responses" no matter how the thread evolves.
         */
        if (
            ! $isInbound
            && $conversation->first_response_seconds === null
            && $conversation->last_inbound_at
        ) {
            $seconds = $sentAt->getTimestamp() - $conversation->last_inbound_at->getTimestamp();

            if ($seconds >= 0) {
                $updates['first_response_seconds'] = $seconds;
            }
        }

        if ($updates) {
            $conversation->update($updates);
        }
    }

    /**
     * Marks the conversation as read up to now. Read state is only moved
     * forward — an agent opening an old conversation should not make newer
     * messages look read.
     */
    public function markAsRead(int $conversationId): void
    {
        $this->model->newQuery()
            ->whereKey($conversationId)
            ->update(['agent_last_read_at' => now()]);
    }

    /**
     * Dismisses a handled conversation from the default inbox scopes.
     * Reversible by design — see `reopen()` — and undone automatically the
     * moment the customer writes in again (see `recordMessage()`).
     */
    public function close(int $conversationId): void
    {
        $this->model->newQuery()
            ->whereKey($conversationId)
            ->update(['closed_at' => now()]);
    }

    public function reopen(int $conversationId): void
    {
        $this->model->newQuery()
            ->whereKey($conversationId)
            ->update(['closed_at' => null]);
    }
}
