<?php
namespace Taphra\Traits;

/**
 * Automatically sets `created_at` on INSERT and `updated_at` on every save.
 *
 * Usage in a DataStore subclass:
 *   class PostDataStore extends AppDataStore {
 *       use \Taphra\Traits\Timestamps;
 *   }
 *
 * Configuration (set on the DataStore class):
 *   protected $createdAtColumn = 'created_at';   // column name
 *   protected $updatedAtColumn = 'updated_at';   // column name
 *   protected $timestampFormat = 'datetime';      // 'datetime' | 'unix'
 *
 * The format 'datetime' produces 'Y-m-d H:i:s'; 'unix' produces a Unix integer.
 */
trait Timestamps
{
    /** Column that stores the creation time. Set to null to disable. */
    protected $createdAtColumn = 'created_at';

    /** Column that stores the last-update time. Set to null to disable. */
    protected $updatedAtColumn = 'updated_at';

    /**
     * Timestamp format.
     *   'datetime' → 'Y-m-d H:i:s'
     *   'unix'     → Unix timestamp integer
     */
    protected $timestampFormat = 'datetime';

    /**
     * Inject timestamps into data before every save(), then run the parent
     * class's beforeSave(), which serialises the cast columns (an `object` or
     * `array` cast back to JSON, and so on).
     *
     * @param  mixed $data  The data being saved.
     * @return bool  What the parent's beforeSave() returns (false cancels the save).
     */
    public function beforeSave(mixed $data): bool
    {
        $now = $this->currentTimestamp();

        // updated_at: set on every save
        if ($this->updatedAtColumn) {
            $this->activeRecord[$this->updatedAtColumn] = $now;
        }

        // created_at: set only on INSERT (insertWhenSave is true)
        if ($this->createdAtColumn && $this->insertWhenSave) {
            $this->activeRecord[$this->createdAtColumn] = $now;
        }

        // The trait's method replaces DataStore::beforeSave() in the class
        // that uses it; call it, as the docs ask of every override.
        $parent = get_parent_class(self::class);
        if ($parent !== false && method_exists($parent, 'beforeSave')) {
            return parent::beforeSave($data);
        }
        return true;
    }

    // -------------------------------------------------------------------------
    // Helper
    // -------------------------------------------------------------------------

    /**
     * The current time in $timestampFormat: a Unix time, or 'Y-m-d H:i:s'.
     *
     * @return string|int
     */
    private function currentTimestamp(): string|int
    {
        if ($this->timestampFormat === 'unix') {
            return time();
        }
        return date('Y-m-d H:i:s');
    }
}
