<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\RecordsAuthor;
use Illuminate\Database\Eloquent\Model;

/**
 * @author  Rajeev Gupta
 *
 * @purpose A document / email / SMS / push design with {{placeholders}}: platform defaults (client_id NULL) and a client's own copies.
 */
class Template extends Model
{
    use RecordsAuthor;

    protected $primaryKey = 'template_id';

    protected $guarded = ['template_id'];

    protected function casts(): array
    {
        return [
            'is_default' => 'boolean',
            'is_active' => 'boolean',
        ];
    }
}
