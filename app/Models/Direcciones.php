<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Direcciones extends Model
{
    use HasFactory;

    protected static function booted()
    {
        static::saving(function (Direcciones $direccion) {
            $provResuelta = self::normalizarCodigoProvincia($direccion->id_provincia);
            if ($provResuelta !== null) {
                $direccion->id_provincia = $provResuelta;
            }

            $munResuelto = self::normalizarCodigoMunicipio($direccion->id_municipio, $direccion->id_provincia);
            if ($munResuelto !== null) {
                $direccion->id_municipio = $munResuelto;
            }
        });

        static::saved(function ($direccion) {
            \Illuminate\Support\Facades\Cache::flush();
        });

        static::deleted(function ($direccion) {
            \Illuminate\Support\Facades\Cache::flush();
        });
    }

    // Configuración básica del modelo
    protected $table = 'direcciones';
    protected $primaryKey = 'id_direccion';
    public $incrementing = false;
    public $timestamps = false; // Desactiva created_at y updated_at

    // Campos asignables masivamente
    protected $fillable = [
       'id_direccion',
        'calle',
        'N_casa_edificio',
        'apto',
        'id_provincia',
        'id_municipio',
        'geolocalizacion',
        'id_user',
        'sector',
        'telefono_contacto',
        'es_predeterminada'

    ];

    // Relaciones
    public function usuario()
    {
        return $this->belongsTo(User::class, 'id_user');
    }

    public function plan()
    {
        // Direcciones no tiene id_plan — relación eliminada para evitar errores
        // Si se necesita plan, acceder via $direccion->usuario->tiposUsuario
        return null;
    }

    public function provincia()
    {
        return $this->belongsTo(Provincia::class, 'id_provincia');
    }

    public function municipio()
    {
        return $this->belongsTo(Municipio::class, 'id_municipio');
    }

    public function items()
    {
        return $this->hasMany(Item::class, 'id_user');
    }

    public function carritos()
    {
        return $this->hasMany(Carrito::class, 'id_user');
    }

    public function tarjetasPago()
    {
        return $this->hasMany(TarjetaPago::class, 'id_user');
    }

    /**
     * Normaliza un código numérico legacy de provincia (ej. '1' → '01') si existe en catálogo.
     */
    public static function normalizarCodigoProvincia(?string $idProvincia): ?string
    {
        if ($idProvincia === null) {
            return null;
        }
        $raw = trim((string) $idProvincia);
        if ($raw === '' || !ctype_digit($raw)) {
            return $raw === '' ? null : $raw;
        }

        $padded = str_pad($raw, 2, '0', STR_PAD_LEFT);
        if ($padded !== $raw && Provincia::where('id_provincia', $padded)->exists()) {
            return $padded;
        }

        return $raw;
    }

    /**
     * Normaliza un código legacy de municipio (ej. '1' → '01-01') si existe en catálogo.
     */
    public static function normalizarCodigoMunicipio(?string $idMunicipio, ?string $idProvincia = null): ?string
    {
        if ($idMunicipio === null) {
            return null;
        }
        $raw = trim((string) $idMunicipio);
        if ($raw === '' || !ctype_digit($raw)) {
            return $raw === '' ? null : $raw;
        }

        $prov = self::normalizarCodigoProvincia($idProvincia) ?? '01';
        $paddedMun = str_pad($raw, 2, '0', STR_PAD_LEFT);

        foreach (["{$paddedMun}-{$prov}", "{$prov}-{$paddedMun}"] as $candidato) {
            if (Municipio::where('id_municipio', $candidato)->exists()) {
                return $candidato;
            }
        }

        return Municipio::where('id_provincia', $prov)->orderBy('id_municipio')->value('id_municipio') ?? $raw;
    }

    /**
     * Nombre legible de la provincia (resuelve códigos legacy sin cero a la izquierda y nunca devuelve el ID crudo).
     */
    public function getNombreProvinciaAttribute(): string
    {
        $nombre = $this->provincia?->provincia;
        if (!empty($nombre)) {
            return $nombre;
        }

        $codigoNormalizado = self::normalizarCodigoProvincia($this->id_provincia);
        if ($codigoNormalizado && $codigoNormalizado !== trim((string) $this->id_provincia)) {
            return Provincia::where('id_provincia', $codigoNormalizado)->value('provincia') ?? 'N/A';
        }

        return 'N/A';
    }

    /**
     * Nombre legible del municipio (resuelve códigos legacy y nunca devuelve el ID crudo).
     */
    public function getNombreMunicipioAttribute(): string
    {
        $nombre = $this->municipio?->municipio;
        if (!empty($nombre)) {
            return $nombre;
        }

        $codigoNormalizado = self::normalizarCodigoMunicipio($this->id_municipio, $this->id_provincia);
        if ($codigoNormalizado && $codigoNormalizado !== trim((string) $this->id_municipio)) {
            return Municipio::where('id_municipio', $codigoNormalizado)->value('municipio') ?? 'N/A';
        }

        return 'N/A';
    }
}
