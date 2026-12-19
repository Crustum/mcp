<?php
declare(strict_types=1);

use Cake\Database\Schema\TableSchema;
use Cake\Datasource\ConnectionManager;
use Cake\ORM\TableRegistry;
use Crustum\Tessera\Tessera;

/**
 * Drop a test table through the schema dialect when it exists.
 *
 * @param string $name Table name
 * @return void
 */
function oauthTestDropTable(string $name): void
{
    $connection = ConnectionManager::get('test');

    if (!in_array($name, $connection->getSchemaCollection()->listTables(), true)) {
        return;
    }

    foreach ((new TableSchema($name))->dropSql($connection) as $sql) {
        $connection->execute($sql);
    }
}

/**
 * Create a test table from a schema definition.
 *
 * @param \Cake\Database\Schema\TableSchema $schema Table schema
 * @return void
 */
function oauthTestCreateTable(TableSchema $schema): void
{
    $connection = ConnectionManager::get('test');
    oauthTestDropTable($schema->name());

    foreach ($schema->createSql($connection) as $sql) {
        $connection->execute($sql);
    }
}

/**
 * Build the OAuth clients table schema used by registration tests.
 *
 * @param list<string> $metadataColumns Metadata columns to include
 * @param bool $withScopes Whether to include the scopes column
 * @param bool $withGrantTypes Whether to include the grant_types column
 * @param string|null $scopesDefault Default value for the scopes column
 * @param string $table Table name
 * @return \Cake\Database\Schema\TableSchema
 */
function oauthTestClientsSchema(array $metadataColumns = ['logo_uri', 'client_uri'], bool $withScopes = true, bool $withGrantTypes = true, ?string $scopesDefault = null, string $table = 'oauth_clients'): TableSchema
{
    $schema = new TableSchema($table);
    $schema->addColumn('id', ['type' => 'string', 'length' => 36, 'null' => false]);
    $schema->addColumn('owner_id', ['type' => 'string', 'length' => 36, 'null' => true]);
    $schema->addColumn('owner_type', ['type' => 'string', 'length' => 255, 'null' => true]);
    $schema->addColumn('name', ['type' => 'string', 'length' => 255, 'null' => false]);
    $schema->addColumn('secret', ['type' => 'string', 'length' => 255, 'null' => true]);
    $schema->addColumn('provider', ['type' => 'string', 'length' => 255, 'null' => true]);
    $schema->addColumn('redirect_uris', ['type' => 'text', 'null' => false]);

    if ($withGrantTypes) {
        $schema->addColumn('grant_types', ['type' => 'text', 'null' => false]);
    }

    $schema->addColumn('revoked', ['type' => 'boolean', 'null' => false, 'default' => false]);
    $schema->addColumn('created', ['type' => 'datetime', 'null' => true]);
    $schema->addColumn('modified', ['type' => 'datetime', 'null' => true]);

    foreach ($metadataColumns as $column) {
        $schema->addColumn($column, ['type' => 'string', 'length' => 2048, 'null' => true]);
    }

    if ($withScopes) {
        $scopes = ['type' => 'json', 'null' => true];
        if ($scopesDefault !== null) {
            $scopes['default'] = $scopesDefault;
        }
        $schema->addColumn('scopes', $scopes);
    }

    $schema->addConstraint('primary', ['type' => 'primary', 'columns' => ['id']]);

    return $schema;
}

/**
 * Recreate the OAuth clients, auth codes and access tokens tables.
 *
 * Stateless resolution probes for existing codes/tokens of the derived id.
 *
 * @param list<string> $metadataColumns Metadata columns to include
 * @param bool $withScopes Whether to include the scopes column
 * @param bool $withGrantTypes Whether to include the grant_types column
 * @param string|null $scopesDefault Default value for the scopes column
 * @return void
 */
function oauthTestCreateClientsTables(array $metadataColumns = ['logo_uri', 'client_uri'], bool $withScopes = true, bool $withGrantTypes = true, ?string $scopesDefault = null): void
{
    TableRegistry::getTableLocator()->clear();
    oauthTestCreateTable(oauthTestClientsSchema($metadataColumns, $withScopes, $withGrantTypes, $scopesDefault));

    foreach (['oauth_auth_codes', 'oauth_access_tokens'] as $name) {
        $schema = new TableSchema($name);
        $schema->addColumn('id', ['type' => 'string', 'length' => 36, 'null' => false]);
        $schema->addColumn('client_id', ['type' => 'string', 'length' => 36, 'null' => true]);
        $schema->addColumn('scopes', ['type' => 'json', 'null' => true]);
        $schema->addConstraint('primary', ['type' => 'primary', 'columns' => ['id']]);
        oauthTestCreateTable($schema);
    }

    // Reflect the scopes column as json on the shared table instance, as the
    // clients table itself does for redirect_uris and grant_types. Sqlite
    // stores json columns as TEXT, so reflection would otherwise lose the type.
    $clientsSchema = Tessera::clientsTable()->getSchema();
    if ($clientsSchema->hasColumn('scopes')) {
        $clientsSchema->setColumnType('scopes', 'json');
    }
}
