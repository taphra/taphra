<?php
namespace App\DataStores;

use Taphra\Traits\Timestamps;

class PostDataStore extends AppDataStore
{
    use Timestamps;

    public $objectName = 'posts';
    protected $fillable = ['user_id', 'title', 'body'];
    protected $casts = ['id' => 'int', 'user_id' => 'int'];
}
