<?php

namespace App\Http\Controllers\Api;

use App\Models\Channel;
use Illuminate\Http\JsonResponse;

// Canaux de réservation (classe Canal du diagramme).
class ChannelController extends ReferenceListController
{
    protected function model(): string
    {
        return Channel::class;
    }

    protected function table(): string
    {
        return 'channels';
    }

    // Le canal « en ligne » est celui de la réservation sur NADCEL : il ne
    // peut pas être désactivé.
    protected function setActive(int $id, bool $active): JsonResponse
    {
        if (!$active && Channel::whereKey($id)->value('is_online')) {
            return response()->json(['errors' => ['channel' => ['Le canal en ligne ne peut pas être désactivé.']]], 422);
        }

        return parent::setActive($id, $active);
    }
}
