<?php

namespace Addons\WhatsApp\Services;

use Addons\WhatsApp\Repositories\WhatsAppConversationRepository;
use Addons\WhatsApp\Repositories\WhatsAppSettingRepository;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Webkul\Contact\Repositories\PersonRepository;
use Webkul\Lead\Repositories\LeadRepository;
use Webkul\Lead\Repositories\PipelineRepository;
use Webkul\Lead\Repositories\SourceRepository;
use Webkul\Lead\Repositories\TypeRepository;

/**
 * Passive lead capture (2.2): resolves a WhatsApp chat to a CRM Lead so a
 * Lead exists the moment a customer writes in, with no chat UI required.
 * The full multiagent chat panel (2.3) reads/writes on top of the same
 * conversation this creates.
 */
class WhatsAppLeadCreator
{
    public function __construct(
        protected WhatsAppConversationRepository $conversationRepository,
        protected WhatsAppSettingRepository $whatsAppSettingRepository,
        protected PersonRepository $personRepository,
        protected LeadRepository $leadRepository,
        protected PipelineRepository $pipelineRepository,
        protected SourceRepository $sourceRepository,
        protected TypeRepository $typeRepository,
    ) {}

    /**
     * Find or create the conversation for this chat, and — if it isn't
     * linked to a Lead yet — match it to an existing Person/Lead by phone
     * or create a new one.
     */
    public function resolveConversation(string $remoteJid, string $phoneNumber, ?int $forcedOwnerId = null, ?string $contactName = null)
    {
        $conversation = $this->conversationRepository->findOrCreateByRemoteJid($remoteJid, $phoneNumber);

        /**
         * Refreshed on every inbound message, not just the first: people
         * rename themselves, and the newest name is the one the agent will
         * recognise. Kept even once the conversation has a Lead, so a
         * `@lid` thread that was captured as digits gains a name as soon as
         * the contact writes again.
         */
        if ($contactName && $conversation->contact_name !== $contactName) {
            $conversation->update(['contact_name' => $contactName]);
        }

        if ($conversation->lead_id) {
            return $conversation;
        }

        /**
         * The webhook runs synchronously, so two messages from the same
         * customer in the same second both used to read a null `lead_id` and
         * both built a Lead — the second write won and the first Lead was
         * left orphaned: listed under Leads, attached to no conversation, and
         * so invisible in the inbox. Locking the row makes the check and the
         * write a single step.
         */
        return DB::transaction(function () use ($conversation, $phoneNumber, $forcedOwnerId, $contactName) {
            $locked = $conversation->newQuery()->lockForUpdate()->find($conversation->id);

            if ($locked->lead_id) {
                return $locked;
            }

            $person = $this->findPersonByPhone($phoneNumber);

            $lead = $person
                ? $person->leads()->orderByDesc('updated_at')->first()
                : null;

            if (! $lead) {
                $lead = $this->createLead($phoneNumber, $person, $forcedOwnerId, $contactName);
            }

            if ($lead) {
                $locked->update([
                    'person_id' => $lead->person_id,
                    'lead_id' => $lead->id,
                ]);

                $locked->refresh();
            }

            return $locked;
        });
    }

    /**
     * An agent claiming a conversation from the inbox's "unassigned" tab.
     *
     * A conversation ends up with no Lead when capture could not resolve an
     * owner (empty assignment pool, or the Lead was deleted afterwards). The
     * messages are all still there — this gives them a Lead again, owned by
     * whoever picked it up, so it stops being invisible to every scoped view.
     */
    public function claimForUser($conversation, int $userId)
    {
        if ($conversation->lead_id) {
            return null;
        }

        /**
         * Same lock as `resolveConversation`, for the same reason: two agents
         * hitting "take" on the same unassigned conversation would otherwise
         * both be handed it, and only one of the two Leads stays reachable.
         */
        return DB::transaction(function () use ($conversation, $userId) {
            $locked = $conversation->newQuery()->lockForUpdate()->find($conversation->id);

            if ($locked->lead_id) {
                return null;
            }

            $person = $locked->person_id
                ? $this->personRepository->find($locked->person_id)
                : $this->findPersonByPhone($locked->phone_number);

            $lead = $person
                ? $person->leads()->orderByDesc('updated_at')->first()
                : null;

            if (! $lead) {
                $lead = $this->createLead($locked->phone_number, $person, $userId);
            }

            if (! $lead) {
                return null;
            }

            $locked->update([
                'person_id' => $lead->person_id,
                'lead_id' => $lead->id,
            ]);

            return $lead;
        });
    }

    /**
     * Same matching rule as the rest of the CRM's phone-based lookups
     * (Zadarma's PhoneLeadMatcher, Bryan's lead-unification criteria):
     * digits-only comparison against the last significant digits, since
     * `contact_numbers` is free-form text. `phoneNumber` here is already
     * digits-only — it's extracted straight from WhatsApp's JID.
     */
    protected function findPersonByPhone(string $phoneNumber)
    {
        /**
         * Normalised rather than trusted to already be digits: the value comes
         * from the webhook payload, and a `%` or `_` reaching the `LIKE` below
         * would widen the match to people who have nothing to do with this
         * number. Stripping non-digits removes the wildcards and the
         * assumption at the same time.
         */
        $digits = preg_replace('/\D+/', '', $phoneNumber);

        $significant = substr($digits, -10);
        $lastFour = substr($digits, -4);

        $candidates = $this->personRepository
            ->getModel()
            ->newQuery()
            ->whereNotNull('contact_numbers')
            ->where('contact_numbers', 'like', '%'.$lastFour.'%')
            ->orderByDesc('updated_at')
            ->get();

        return $candidates->first(function ($candidate) use ($significant) {
            foreach ($candidate->contact_numbers ?? [] as $contactNumber) {
                $candidateDigits = preg_replace('/\D+/', '', $contactNumber['value'] ?? '');

                if ($candidateDigits && str_ends_with($candidateDigits, $significant)) {
                    return true;
                }
            }

            return false;
        });
    }

    /**
     * Creates the Lead (and Person, if none matched) for a first-contact
     * WhatsApp conversation. The owner comes from `AgentAssigner` (fixed,
     * round-robin or least-loaded) — there's no authenticated agent in this
     * webhook context to fall back to, and `leads.user_id` is required (not
     * nullable). If no owner can be resolved at all, the conversation and
     * messages are still recorded; the Lead link is backfilled once an
     * admin configures assignment.
     */
    protected function createLead(string $phoneNumber, $person = null, ?int $forcedOwnerId = null, ?string $contactName = null)
    {
        $ownerId = $forcedOwnerId ?: app(AgentAssigner::class)->nextOwnerId();

        if (empty($ownerId)) {
            Log::warning('WhatsApp lead capture: no owner could be assigned, skipping Lead creation.', [
                'phone_number' => $phoneNumber,
            ]);

            return null;
        }

        $pipeline = $this->pipelineRepository->getDefaultPipeline();
        $stage = $pipeline->stages()->first();

        /**
         * Created when missing instead of falling back to `first()`: sources
         * are seeded in the installation's language, so there is no
         * "WhatsApp" row out of the box and the fallback quietly attributed
         * every WhatsApp lead to whatever came first — "Correo Electrónico"
         * here. Reports by source were wrong from the start because of it.
         */
        $source = $this->sourceRepository->findOneByField('name', 'WhatsApp')
            ?: $this->sourceRepository->create(['name' => 'WhatsApp']);

        /**
         * WhatsApp's own name for the contact when there is one. Meta
         * addresses most contacts by LID now, so `$phoneNumber` is often an
         * opaque 15-digit id — a pipeline of "WhatsApp 237142424973350" rows
         * is unreadable, and the name is the only thing distinguishing them.
         */
        $label = $contactName ?: $phoneNumber;

        $data = [
            'entity_type' => 'leads',
            'title' => "WhatsApp {$label}",
            'lead_value' => 0,
            'status' => 1,
            'user_id' => $ownerId,
            'lead_pipeline_id' => $pipeline->id,
            'lead_pipeline_stage_id' => $stage->id,
            'lead_source_id' => $source->id,
            'lead_type_id' => $this->typeRepository->first()->id,
        ];

        $data['person'] = $person
            ? ['id' => $person->id]
            : [
                'entity_type' => 'persons',
                'name' => $contactName ?: "WhatsApp {$phoneNumber}",
                'emails' => [],
                'contact_numbers' => [['label' => 'work', 'value' => $phoneNumber]],
                'user_id' => $ownerId,
            ];

        return $this->leadRepository->create($data);
    }
}
