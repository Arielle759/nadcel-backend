<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Salon;
use App\Models\Service;
use Illuminate\Http\JsonResponse;

// Catégories de services réellement proposées sur la plateforme, pour le menu
// « Services » du site : seulement les prestations actives de salons en ligne,
// avec le nombre de salons qui les proposent (les plus répandues d'abord).
class CategoryController extends Controller
{
    public function __invoke(): JsonResponse
    {
        // La catégorie vient du catalogue commun des services.
        $categories = Service::query()
            ->withoutGlobalScopes()
            ->setEagerLoads([])
            ->join('catalog_services', 'catalog_services.id', '=', 'services.catalog_service_id')
            ->where('services.is_active', true)
            ->whereNull('services.deleted_at')
            ->whereIn('services.salon_id', Salon::public()->select('id'))
            ->selectRaw('catalog_services.category as category, COUNT(DISTINCT services.salon_id) as salons_count')
            ->groupBy('catalog_services.category')
            ->orderByDesc('salons_count')
            ->orderBy('catalog_services.category')
            ->toBase()
            ->get()
            ->map(fn ($row) => ['name' => $row->category, 'salons_count' => (int) $row->salons_count]);

        return response()->json($categories);
    }
}
