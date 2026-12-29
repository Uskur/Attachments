<?php
declare(strict_types=1);

use Cake\Controller\Controller;
use Cake\Database\Schema\TableSchema;
use Cake\Datasource\ConnectionManager;

$applicationRoot = dirname(__DIR__, 4);
$loader = require $applicationRoot . '/vendor/autoload.php';
$loader->addPsr4('Uskur\\Attachments\\Test\\', __DIR__ . '/');

// The host bootstrap guards its dedicated test database before rebuilding the schema.
require $applicationRoot . '/tests/bootstrap.php';

// Package controllers inherit the host base in production. Use CakePHP's base in package tests.
class_alias(Controller::class, 'App\\Controller\\AppController');

$connection = ConnectionManager::get('test');
if ($connection->config()['database'] !== 'test') {
    throw new RuntimeException('Tests require the dedicated test database named test.');
}
// A generic owner table keeps package tests independent of host domain models.
$connection->execute('DROP TABLE IF EXISTS attachment_test_owners');
$schema = new TableSchema('attachment_test_owners');
$schema->addColumn('id', ['type' => 'uuid', 'null' => false]);
$schema->addColumn('name', ['type' => 'string', 'length' => 100, 'null' => false]);
$schema->addConstraint('primary', ['type' => 'primary', 'columns' => ['id']]);
if (!in_array('attachment_test_owners', $connection->getSchemaCollection()->listTables(), true)) {
    foreach ($schema->createSql($connection) as $statement) {
        $connection->execute($statement);
    }
}
