<?php

declare(strict_types=1);

use App\Mcp\Server;
use PHPUnit\Framework\TestCase;

function getDatabaseConnection(): PDO
{
    return $GLOBALS['mcp_test_pdo'];
}

class ServerTest extends TestCase
{
    private Server $server;

    protected function setUp(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $pdo->sqliteCreateFunction('NOW', fn() => '2026-01-01');
        $pdo->exec('PRAGMA foreign_keys=ON;
            CREATE TABLE lieu (id INTEGER PRIMARY KEY, nom TEXT NOT NULL, adresse TEXT, plan_acces TEXT, updated_at TEXT);
            CREATE TABLE troupe (id INTEGER PRIMARY KEY, nom TEXT NOT NULL, email_contact TEXT, updated_at TEXT);
            CREATE TABLE piece (id INTEGER PRIMARY KEY, titre TEXT NOT NULL, auteur TEXT, synopsis TEXT, troupe_id INTEGER,
                type TEXT, duree_minutes INTEGER, age_minimum INTEGER, affiche_vignette TEXT, updated_at TEXT);
            CREATE TABLE representation (id INTEGER PRIMARY KEY, piece_id INTEGER, lieu_id INTEGER, date_debut TEXT,
                max_spectateurs INTEGER, date_limite_reservation TEXT, gratuit BOOLEAN, annulee BOOLEAN, updated_at TEXT);
            CREATE TABLE representation_prix (id INTEGER PRIMARY KEY, representation_id INTEGER, categorie TEXT, prix REAL);
            CREATE TABLE representation_paiement (id INTEGER PRIMARY KEY, representation_id INTEGER, mode TEXT);
            CREATE TABLE programmation (id INTEGER PRIMARY KEY, nom TEXT, date_debut TEXT, date_fin TEXT, affiche_vignette TEXT, updated_at TEXT);
            CREATE TABLE programmation_representation (programmation_id INTEGER REFERENCES programmation(id),
                representation_id INTEGER REFERENCES representation(id), PRIMARY KEY (programmation_id, representation_id));
            CREATE TABLE commentaire (id INTEGER PRIMARY KEY, representation_id INTEGER, nom TEXT, note INTEGER,
                commentaire TEXT, date_creation TEXT DEFAULT CURRENT_TIMESTAMP, valide BOOLEAN DEFAULT FALSE);');
        $GLOBALS['mcp_test_pdo'] = $pdo;
        $this->server = new Server();
    }

    private function request(string $method, array $params = []): array
    {
        return $this->server->dispatch(json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => (object) $params]));
    }

    private function call(string $name, array $arguments = []): array
    {
        return $this->request('tools/call', ['name' => $name, 'arguments' => (object) $arguments])['result'];
    }

    public function testProtocolAndDiscovery(): void
    {
        $this->assertSame('2025-03-26', $this->request('initialize', ['protocolVersion' => '2025-03-26'])['result']['protocolVersion']);
        $tools = array_column($this->request('tools/list')['result']['tools'], 'name');
        foreach (['lieu', 'troupe', 'piece', 'representation', 'programmation'] as $entity) {
            foreach (['list', 'get', 'create', 'update', 'delete'] as $action) {
                $this->assertContains($entity . '_' . $action, $tools);
            }
        }
        $this->assertContains('reservation_create', $tools);
        $this->assertNull($this->server->dispatch('{"jsonrpc":"2.0","method":"notifications/initialized"}'));
        $this->assertSame(-32700, $this->server->dispatch('{')['error']['code']);
        $this->assertSame(-32601, $this->request('unknown')['error']['code']);
    }

    public function testCrudAndPartialUpdates(): void
    {
        $created = json_decode($this->call('lieu_create', ['nom' => 'Salle', 'adresse' => 'Rue'])['content'][0]['text'], true);
        $this->assertSame('Salle', $created['nom']);
        $id = $created['id'];
        $updated = json_decode($this->call('lieu_update', ['id' => $id, 'nom' => 'Théâtre'])['content'][0]['text'], true);
        $this->assertSame('Rue', $updated['adresse']);
        $this->assertSame('Théâtre', json_decode($this->call('lieu_get', ['id' => $id])['content'][0]['text'], true)['nom']);
        $this->assertCount(1, json_decode($this->call('lieu_list')['content'][0]['text'], true));
        $this->assertTrue(json_decode($this->call('lieu_delete', ['id' => $id])['content'][0]['text'], true)['deleted']);
        $this->assertTrue($this->call('lieu_get', ['id' => $id])['isError']);
    }

    public function testAssociationsAndRollback(): void
    {
        $rep = json_decode($this->call('representation_create', [
            'piece_id' => 1, 'date_debut' => '2030-01-01 20:00', 'max_spectateurs' => 100,
            'prix' => [['categorie' => 'Normal', 'prix' => 12]], 'paiements' => ['cb'],
        ])['content'][0]['text'], true);
        $this->assertCount(1, $rep['prix']);
        $rep = json_decode($this->call('representation_update', ['id' => $rep['id'], 'max_spectateurs' => 50])['content'][0]['text'], true);
        $this->assertCount(1, $rep['prix']);
        $prog = json_decode($this->call('programmation_create', [
            'nom' => 'Festival', 'date_debut' => '2030-01-01', 'date_fin' => '2030-01-02',
            'representations' => [$rep['id']],
        ])['content'][0]['text'], true);
        $this->assertCount(1, $prog['representations']);
        $this->assertTrue($this->call('programmation_update', ['id' => $prog['id'], 'nom' => 'Erreur', 'representations' => [999]])['isError']);
        $prog = json_decode($this->call('programmation_get', ['id' => $prog['id']])['content'][0]['text'], true);
        $this->assertSame('Festival', $prog['nom']);
        $this->assertCount(1, $prog['representations']);
    }

    public function testInputValidation(): void
    {
        foreach ([
            ['lieu_create', ['nom' => '']],
            ['lieu_create', ['nom' => 'Salle', 'inconnu' => 'x']],
            ['piece_update', ['id' => '1']],
            ['representation_create', ['piece_id' => 1, 'date_debut' => 'invalid', 'max_spectateurs' => 10]],
            ['programmation_create', ['nom' => 'X', 'date_debut' => '2030-02-01', 'date_fin' => '2030-01-01']],
        ] as [$name, $args]) {
            $this->assertTrue($this->call($name, $args)['isError']);
        }
    }

    public function testComments(): void
    {
        $rep = json_decode($this->call('representation_create', [
            'piece_id' => 1, 'date_debut' => '2030-01-01', 'max_spectateurs' => 100,
        ])['content'][0]['text'], true);
        $args = ['representation_id' => $rep['id'], 'nom' => 'Spectateur', 'commentaire' => 'Bravo', 'note' => 5];
        $this->assertTrue($this->call('commentaire_create', array_replace($args, ['note' => 6]))['isError']);
        $comment = json_decode($this->call('commentaire_create', $args)['content'][0]['text'], true);
        $this->assertCount(1, json_decode($this->call('commentaire_list', ['representation_id' => $rep['id']])['content'][0]['text'], true));
        $this->call('commentaire_valider', ['id' => $comment['id']]);
        $comments = json_decode($this->call('commentaire_list', ['representation_id' => $rep['id']])['content'][0]['text'], true);
        $this->assertTrue($comments[0]['valide']);
        $this->call('commentaire_delete', ['id' => $comment['id']]);
        $this->assertCount(0, json_decode($this->call('commentaire_list', ['representation_id' => $rep['id']])['content'][0]['text'], true));
    }
}
