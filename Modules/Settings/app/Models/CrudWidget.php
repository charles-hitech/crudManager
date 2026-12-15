<?php

namespace Modules\Settings\Models;

use Illuminate\Database\Eloquent\Model;
use Modules\Core\Traits\UsesCentralConnection;

/** A saved CRUD widget: a table and how it is listed / edited (see CrudSchemaMapper::sanitize for the config shape). */
class CrudWidget extends Model
{
    use UsesCentralConnection;

    protected $table = 'crud_widgets';

    protected $fillable = ['slug', 'title', 'table_name', 'primary_key', 'config', 'is_active', 'per_page', 'created_by'];

    protected $casts = ['config' => 'array', 'is_active' => 'boolean', 'per_page' => 'integer'];
}
