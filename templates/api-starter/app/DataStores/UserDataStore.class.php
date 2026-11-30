<?php
namespace App\DataStores;

use Taphra\Traits\Timestamps;

class UserDataStore extends AppDataStore
{
    use Timestamps;

    public $objectName = 'users';
    protected $fillable = ['name', 'email', 'password'];

    /** What the API shows of a user: never the password hash. */
    public static function publicFields(array|object $user): array
    {
        $row = is_array($user) ? $user : $user->toArray();
        return ['id' => (int) $row['id'], 'name' => $row['name'], 'email' => $row['email']];
    }
}
