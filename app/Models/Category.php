<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\RecordsAuthor;
use Illuminate\Database\Eloquent\Model;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Product category of a business; the name is unique within the business.
 */
class Category extends Model
{
    use RecordsAuthor;

    protected $primaryKey = 'category_id';

    protected $guarded = ['category_id'];
}
