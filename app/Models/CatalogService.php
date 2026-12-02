<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Catalogue commun des services (classe Service du diagramme) : un même
 * service n'existe qu'une fois et peut être proposé par plusieurs salons.
 *
 * @property int $id
 * @property string $name
 * @property string $name_key
 * @property string $category
 */
class CatalogService extends Model
{
    protected $fillable = ['name', 'name_key', 'category'];

    public function offers(): HasMany
    {
        return $this->hasMany(Service::class);
    }

    public static function keyFor(string $name): string
    {
        return mb_strtolower(self::clean($name));
    }

    public static function clean(string $name): string
    {
        return trim(preg_replace('/\s+/u', ' ', $name));
    }

    /** Retrouve le service du catalogue portant ce nom, ou l'ajoute. */
    public static function resolve(string $name, ?string $category): self
    {
        return static::firstOrCreate(
            ['name_key' => self::keyFor($name)],
            ['name' => self::clean($name), 'category' => $category ?? 'Autres'],
        );
    }
}
