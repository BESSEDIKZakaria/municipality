<?php
declare(strict_types=1);

/**
 * Unified MongoDB Connection layer for PHP.
 * Supports:
 * 1. 'atlas' mode: Uses MongoDB Atlas HTTPS Data API (no PHP extensions required).
 * 2. 'native' mode: Uses PHP native MongoDB extension (MongoDB\Driver\Manager) for local/remote MongoDB servers.
 */

class MongoDBConnection
{
    private string $mode;
    private string $database;
    
    // Atlas specific variables
    private string $atlasUrl = '';
    private string $atlasApiKey = '';
    private string $atlasCluster = '';
    
    // Native driver manager
    private ?$entropyManager = null; // MongoDB\Driver\Manager

    public function __construct()
    {
        // Load env variables once
        $envFile = dirname(__DIR__) . '/.env.php';
        if (is_file($envFile)) {
            require_once $envFile;
        }

        $this->mode = strtolower((string) (getenv('MONGODB_MODE') ?: 'atlas'));
        $this->database = (string) (getenv('MONGODB_DB') ?: 'municipal_assets');

        if ($this->mode === 'native') {
            if (!extension_loaded('mongodb')) {
                // Auto fallback to atlas if extension is missing
                $this->mode = 'atlas';
            } else {
                $uri = (string) (getenv('MONGODB_NATIVE_URI') ?: 'mongodb://localhost:27017');
                $this->entropyManager = new MongoDB\Driver\Manager($uri);
            }
        }

        if ($this->mode === 'atlas') {
            $this->atlasUrl = rtrim((string) getenv('MONGODB_URL'), '/');
            $this->atlasApiKey = (string) getenv('MONGODB_API_KEY');
            $this->atlasCluster = (string) getenv('MONGODB_CLUSTER');
        }
    }

    public function getMode(): string
    {
        return $this->mode;
    }

    public function getDatabaseName(): string
    {
        return $this->database;
    }

    /**
     * Executes HTTP POST request to MongoDB Atlas Data API
     */
    private function postAtlas(string $action, array $body): array
    {
        if (empty($this->atlasUrl) || empty($this->atlasApiKey)) {
            throw new RuntimeException('MongoDB Atlas URL or API Key is not configured. Check backend/.env.php.');
        }

        $endpoint = $this->atlasUrl . '/action/' . $action;
        $body['dataSource'] = $this->atlasCluster;
        $body['database'] = $this->database;
        $json = json_encode($body, JSON_UNESCAPED_UNICODE);

        $ch = curl_init($endpoint);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $json);
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Content-Type: application/json',
            'Access-Control-Request-Headers: *',
            'api-key: ' . $this->atlasApiKey
        ]);
        curl_setopt($ch, CURLOPT_TIMEOUT, 15);
        
        $response = curl_exec($ch);
        $err = curl_error($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($response === false) {
            throw new RuntimeException("MongoDB Atlas request failed: " . $err);
        }

        $resData = json_decode($response, true);
        if ($httpCode >= 400) {
            $msg = $resData['error'] ?? ($resData['message'] ?? $response);
            throw new RuntimeException("MongoDB Atlas error (HTTP $httpCode): " . $msg);
        }

        return $resData ?? [];
    }

    /**
     * Converts native driver document object/bson to standard php array recursively
     */
    private function toArray(mixed $document): mixed
    {
        if (is_object($document) || is_array($document)) {
            $arr = json_decode(json_encode($document), true);
            // Handle MongoDB ObjectId strings
            if (isset($arr['_id']['$oid'])) {
                $arr['_id'] = $arr['_id']['$oid'];
            }
            return $arr;
        }
        return $document;
    }

    public function findOne(string $collection, array $filter = [], array $projection = []): ?array
    {
        if ($this->mode === 'atlas') {
            $body = ['collection' => $collection];
            if (!empty($filter)) {
                $body['filter'] = $filter;
            }
            if (!empty($projection)) {
                $body['projection'] = $projection;
            }
            $res = $this->postAtlas('findOne', $body);
            return $res['document'] ?? null;
        } else {
            $options = ['limit' => 1];
            if (!empty($projection)) {
                $options['projection'] = $projection;
            }
            $query = new MongoDB\Driver\Query($filter, $options);
            $cursor = $this->entropyManager->executeQuery("{$this->database}.{$collection}", $query);
            $docs = iterator_to_array($cursor);
            return !empty($docs) ? $this->toArray($docs[0]) : null;
        }
    }

    public function find(string $collection, array $filter = [], array $sort = [], ?int $limit = null, ?int $skip = null, array $projection = []): array
    {
        if ($this->mode === 'atlas') {
            $body = ['collection' => $collection];
            if (!empty($filter)) {
                $body['filter'] = $filter;
            }
            if (!empty($sort)) {
                $body['sort'] = $sort;
            }
            if ($limit !== null) {
                $body['limit'] = $limit;
            }
            if ($skip !== null) {
                $body['skip'] = $skip;
            }
            if (!empty($projection)) {
                $body['projection'] = $projection;
            }
            $res = $this->postAtlas('find', $body);
            return $res['documents'] ?? [];
        } else {
            $options = [];
            if (!empty($sort)) {
                $options['sort'] = $sort;
            }
            if ($limit !== null) {
                $options['limit'] = $limit;
            }
            if ($skip !== null) {
                $options['skip'] = $skip;
            }
            if (!empty($projection)) {
                $options['projection'] = $projection;
            }
            $query = new MongoDB\Driver\Query($filter, $options);
            $cursor = $this->entropyManager->executeQuery("{$this->database}.{$collection}", $query);
            $docs = iterator_to_array($cursor);
            $result = [];
            foreach ($docs as $doc) {
                $result[] = $this->toArray($doc);
            }
            return $result;
        }
    }

    public function insertOne(string $collection, array $document): string
    {
        if ($this->mode === 'atlas') {
            $res = $this->postAtlas('insertOne', [
                'collection' => $collection,
                'document' => $document
            ]);
            return (string) ($res['insertedId'] ?? '');
        } else {
            $bulk = new MongoDB\Driver\BulkWrite();
            if (!isset($document['_id'])) {
                $document['_id'] = new MongoDB\BSON\ObjectId();
            }
            $id = $bulk->insert($document);
            $this->entropyManager->executeBulkWrite("{$this->database}.{$collection}", $bulk);
            return (string) $id;
        }
    }

    public function updateOne(string $collection, array $filter, array $update, bool $upsert = false): array
    {
        if ($this->mode === 'atlas') {
            return $this->postAtlas('updateOne', [
                'collection' => $collection,
                'filter' => $filter,
                'update' => $update,
                'upsert' => $upsert
            ]);
        } else {
            $bulk = new MongoDB\Driver\BulkWrite();
            $bulk->update($filter, $update, ['multi' => false, 'upsert' => $upsert]);
            $res = $this->entropyManager->executeBulkWrite("{$this->database}.{$collection}", $bulk);
            return [
                'matchedCount' => $res->getMatchedCount(),
                'modifiedCount' => $res->getModifiedCount(),
                'upsertedId' => $res->getUpsertedIds()[0] ?? null
            ];
        }
    }

    public function updateMany(string $collection, array $filter, array $update, bool $upsert = false): array
    {
        if ($this->mode === 'atlas') {
            return $this->postAtlas('updateMany', [
                'collection' => $collection,
                'filter' => $filter,
                'update' => $update,
                'upsert' => $upsert
            ]);
        } else {
            $bulk = new MongoDB\Driver\BulkWrite();
            $bulk->update($filter, $update, ['multi' => true, 'upsert' => $upsert]);
            $res = $this->entropyManager->executeBulkWrite("{$this->database}.{$collection}", $bulk);
            return [
                'matchedCount' => $res->getMatchedCount(),
                'modifiedCount' => $res->getModifiedCount()
            ];
        }
    }

    public function deleteOne(string $collection, array $filter): array
    {
        if ($this->mode === 'atlas') {
            return $this->postAtlas('deleteOne', [
                'collection' => $collection,
                'filter' => $filter
            ]);
        } else {
            $bulk = new MongoDB\Driver\BulkWrite();
            $bulk->delete($filter, ['limit' => 1]);
            $res = $this->entropyManager->executeBulkWrite("{$this->database}.{$collection}", $bulk);
            return ['deletedCount' => $res->getDeletedCount()];
        }
    }

    public function deleteMany(string $collection, array $filter): array
    {
        if ($this->mode === 'atlas') {
            return $this->postAtlas('deleteMany', [
                'collection' => $collection,
                'filter' => $filter
            ]);
        } else {
            $bulk = new MongoDB\Driver\BulkWrite();
            $bulk->delete($filter, ['limit' => 0]);
            $res = $this->entropyManager->executeBulkWrite("{$this->database}.{$collection}", $bulk);
            return ['deletedCount' => $res->getDeletedCount()];
        }
    }

    public function aggregate(string $collection, array $pipeline): array
    {
        if ($this->mode === 'atlas') {
            $res = $this->postAtlas('aggregate', [
                'collection' => $collection,
                'pipeline' => $pipeline
            ]);
            return $res['documents'] ?? [];
        } else {
            // Aggregation in native driver uses command
            $cmd = new MongoDB\Driver\Command([
                'aggregate' => $collection,
                'pipeline' => $pipeline,
                'cursor' => new stdClass,
            ]);
            $cursor = $this->entropyManager->executeCommand($this->database, $cmd);
            $docs = iterator_to_array($cursor);
            $result = [];
            foreach ($docs as $doc) {
                $result[] = $this->toArray($doc);
            }
            return $result;
        }
    }
}
