<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * HR/Admin override of the catalogue in config/employee_kyc.php.
 *
 * A null `is_mandatory` means "use the config default", so shipping a new
 * document type in config needs no data migration and an HR decision still
 * wins over the file.
 */
class KycDocumentConfig extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = ['document_key', 'is_mandatory', 'is_active'];

    protected function casts(): array
    {
        return [
            'is_mandatory' => 'boolean',
            'is_active' => 'boolean',
        ];
    }
}
