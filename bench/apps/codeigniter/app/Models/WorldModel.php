<?php

namespace App\Models;

use CodeIgniter\Model;

class WorldModel extends Model
{
    protected $table         = 'worlds';
    protected $primaryKey    = 'id';
    protected $returnType    = 'array';
    protected $allowedFields = ['random_number'];
}
