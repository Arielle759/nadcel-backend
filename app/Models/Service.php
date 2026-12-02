<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property int $salon_id
 * @property string $name
 * @property string|null $description
 * @property numeric $price
 * @property int $duration
 * @property string $category
 * @property string|null $image
 * @property bool $is_active
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \App\Models\Appointment> $appointments
 * @property-read int|null $appointments_count
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \App\Models\Employee> $employees
 * @property-read int|null $employees_count
 * @property-read \App\Models\Salon|null $salon
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Service newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Service newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Service query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Service whereCategory($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Service whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Service whereDescription($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Service whereDuration($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Service whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Service whereImage($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Service whereIsActive($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Service whereName($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Service wherePrice($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Service whereSalonId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Service whereUpdatedAt($value)
 * @mixin \Eloquent
 */
class Service extends Model
{
    use HasFactory, SoftDeletes;
    protected $fillable = [
        'salon_id',
        'catalog_service_id',
        'name',
        'description',
        'price',
        'duration',
        'category',
        'image',
        'is_active',
    ];

    protected $casts = [
        'price' => 'decimal:2',
        'is_active' => 'boolean',
    ];

    // Cette table est l'offre d'un salon (classe d'association SalonService) :
    // le nom et la catégorie viennent du catalogue commun. Ils restent lisibles
    // et modifiables comme avant (name, category), le catalogue est mis à jour
    // ou retrouvé automatiquement à l'enregistrement.
    protected $with = ['catalogService'];

    protected $appends = ['name', 'category'];

    protected $hidden = ['catalogService'];

    /** @var array{name?: string, category?: string} */
    private array $pendingCatalog = [];

    protected static function booted(): void
    {
        static::saving(function (self $service) {
            if ($service->pendingCatalog === [] && $service->catalog_service_id) {
                return;
            }
            $name = $service->pendingCatalog['name'] ?? $service->catalogService?->name;
            $category = $service->pendingCatalog['category'] ?? $service->catalogService?->category;
            if ($name === null) {
                return;
            }
            $entry = CatalogService::resolve($name, $category);
            $service->catalog_service_id = $entry->id;
            $service->setRelation('catalogService', $entry);
            $service->pendingCatalog = [];
        });
    }

    public function setNameAttribute(string $value): void
    {
        $this->pendingCatalog['name'] = $value;
        $this->syncCatalog();
    }

    public function setCategoryAttribute(string $value): void
    {
        $this->pendingCatalog['category'] = $value;
        $this->syncCatalog();
    }

    /**
     * Rattache l'offre au service du catalogue dès que le nom est connu (sans
     * attendre l'enregistrement, pour fonctionner aussi quand les événements
     * de modèle sont coupés, comme dans les seeders). La catégorie appartient
     * au catalogue : elle ne sert qu'à créer une entrée qui n'existe pas encore.
     */
    private function syncCatalog(): void
    {
        $name = $this->pendingCatalog['name'] ?? $this->catalogService?->name;
        if ($name === null) {
            return;
        }

        $entry = CatalogService::where('name_key', CatalogService::keyFor($name))->first();
        if ($entry === null) {
            $category = $this->pendingCatalog['category'] ?? $this->catalogService?->category;
            if ($category === null) {
                return; // la catégorie arrive juste après (ordre des champs)
            }
            $entry = CatalogService::resolve($name, $category);
        }

        $this->attributes['catalog_service_id'] = $entry->id;
        $this->setRelation('catalogService', $entry);
        $this->pendingCatalog = [];
    }

    public function getNameAttribute(): ?string
    {
        return $this->pendingCatalog['name'] ?? $this->catalogService?->name;
    }

    public function getCategoryAttribute(): ?string
    {
        return $this->pendingCatalog['category'] ?? $this->catalogService?->category;
    }

    public function catalogService(): BelongsTo
    {
        return $this->belongsTo(CatalogService::class);
    }

    // Relations
    public function salon(): BelongsTo
    {
        return $this->belongsTo(Salon::class);
    }

    /** @return BelongsToMany<Employee, $this> */
    public function employees(): BelongsToMany
    {
        return $this->belongsToMany(Employee::class, 'employee_salon_service')
            ->using(EmployeeSalonService::class)
            ->withPivot('id', 'salon_id')
            ->withTimestamps();
    }

    public function appointments(): HasMany
    {
        return $this->hasMany(Appointment::class);
    }
}