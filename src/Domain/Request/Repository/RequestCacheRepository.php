<?php

namespace App\Domain\Request\Repository;

use App\Utils\Cache\StaticCache;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Query\Builder;

class RequestCacheRepository {
    private $connection;

    /** Whether static_cache is known to exist in this process (Phase 17: checked on first use, not per page view) */
    private static $tableReady = false;

    public function __construct(Manager $connection) {
        $this->connection = $connection;
    }

    private function ensureTable() {
        if (self::$tableReady) {
            return;
        }
        $schema = $this->connection->getConnection()->getSchemaBuilder();
        if (!$schema->hasTable('static_cache')) {
            $schema->create('static_cache', function ($table) {
                $table->increments('id');
                $table->string('cache_key')->index();
                $table->text('filename');
                $table->text('type');
                $table->timestamps();
            });
        }
        self::$tableReady = true;
    }

    public function createCache($cacheKey, $filename) {
        $this->ensureTable();
        $values = [
            'cache_key' => $cacheKey,
            'filename' => $filename,
            "type" => "page",
            "created_at" => date("Y-m-d H:i:s"),
            "updated_at" => date("Y-m-d H:i:s")
        ];

        $cache = $this->connection->table('static_cache')->where("cache_key", "=", $cacheKey)->where("filename", "=", $filename)->first();

        if($cache && $cache->id) {
            return (int) $this->connection->table('static_cache')->where("cache_key", "=", $cacheKey)->where("filename", "=", $filename)->update($values);
        }
        else {
            return (int) $this->connection->table('static_cache')->insert($values);
        }

        
    }

    public function invalidateAllCache() {
        $this->ensureTable();
        $cachedPages = $this->connection->table("static_cache")->get();

        // Clear page/request caches from DB
        $deleted = $this->deleteCache($cachedPages);

        // Also clear all file-based API caches
        $deleted += StaticCache::invalidateAllApiCache();

        return $deleted;
    }

    public function invalidateCache($cacheKeys) {
        $this->ensureTable();
        if(!is_array($cacheKeys)) $cacheKeys = array($cacheKeys);
        $cachedPages = $this->connection->table('static_cache')->whereIn('cache_key', $cacheKeys)->get();

        return $this->deleteCache($cachedPages);
    }

    private function deleteCache($cachedPages) {
        $deletedItems = 0;

        foreach($cachedPages as $cachedPage) {
            $pageDeleted = StaticCache::invalidateCache($cachedPage->filename);

            if($pageDeleted) {
                $success = $this->connection->table('static_cache')->where('id', '=', $cachedPage->id)->delete();
                if($success) {
                    $deletedItems++;
                }
                
            }            
        }
        
        return $deletedItems;
    }
}
