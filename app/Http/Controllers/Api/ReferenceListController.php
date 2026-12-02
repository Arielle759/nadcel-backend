<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Listes de référence gérées par l'administrateur (canaux de réservation,
 * modes de paiement) : consulter, ajouter, modifier, désactiver, réactiver.
 * Rien n'est supprimé : un élément déjà utilisé doit rester dans l'historique.
 */
abstract class ReferenceListController extends Controller
{
    /** @return class-string<Model> */
    abstract protected function model(): string;

    abstract protected function table(): string;

    // GET : éléments actifs, pour les formulaires (gérant).
    public function index(): JsonResponse
    {
        $model = $this->model();

        return response()->json($model::where('is_active', true)->orderBy('id')->get());
    }

    // GET admin : tous les éléments, actifs ou non.
    public function adminIndex(): JsonResponse
    {
        $model = $this->model();

        return response()->json($model::orderBy('id')->get());
    }

    // POST admin : ajouter un élément.
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:60', Rule::unique($this->table(), 'name')],
        ]);

        $code = Str::slug($validated['name'], '_');
        if ($code === '' || $this->model()::where('code', $code)->exists()) {
            return response()->json(['errors' => ['name' => ['Cet élément existe déjà.']]], 422);
        }

        $item = $this->model()::create(['code' => $code, 'name' => trim($validated['name']), 'is_active' => true]);

        return response()->json($item, 201);
    }

    // PATCH admin : renommer un élément (son code ne change pas).
    public function update(Request $request, int $id): JsonResponse
    {
        $item = $this->model()::findOrFail($id);
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:60', Rule::unique($this->table(), 'name')->ignore($item->id)],
        ]);
        $item->update(['name' => trim($validated['name'])]);

        return response()->json($item);
    }

    public function deactivate(int $id): JsonResponse
    {
        return $this->setActive($id, false);
    }

    public function activate(int $id): JsonResponse
    {
        return $this->setActive($id, true);
    }

    protected function setActive(int $id, bool $active): JsonResponse
    {
        $item = $this->model()::findOrFail($id);
        $item->update(['is_active' => $active]);

        return response()->json($item);
    }
}
