<?php

namespace Addons\Zadarma\Repositories;

use Illuminate\Database\UniqueConstraintViolationException;
use Webkul\Core\Eloquent\Repository;

class ZadarmaCallLogRepository extends Repository
{
    /**
     * Specify Model class name
     *
     * @return mixed
     */
    public function model()
    {
        return 'Addons\Zadarma\Contracts\ZadarmaCallLog';
    }

    /**
     * Take ownership of a Zadarma call, or return null if another delivery
     * already has it.
     *
     * Zadarma retries webhooks, and the retries can overlap with the first
     * delivery. Asking "was this processed?" and writing the row afterwards
     * left a window where both deliveries saw an empty table and both went on
     * to build a Lead and an activity. The insert is the claim instead: the
     * unique `pbx_call_id` means the database picks exactly one winner, and
     * the loser gets null rather than an exception.
     */
    public function claim(array $attributes)
    {
        try {
            return $this->model->newQuery()->create($attributes);
        } catch (UniqueConstraintViolationException) {
            return null;
        }
    }

    /**
     * The most recent finished calls handled by a given SIP extension, for
     * the "recent calls" panel next to the softphone dial pad.
     */
    public function recentForExtension(string $extension, int $limit = 15)
    {
        return $this->model->newQuery()
            ->with('lead')
            ->where('internal_extension', $extension)
            ->orderByDesc('created_at')
            ->limit($limit)
            ->get();
    }
}
