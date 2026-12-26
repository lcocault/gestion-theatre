<?php

declare(strict_types=1);

namespace App\Mcp;

use App\Models\{Commentaire, Lieu, Piece, Programmation, Representation, Troupe};
use App\Repositories\{CommentaireRepository, LieuRepository, PieceRepository, ProgrammationRepository, RepresentationRepository, ReservationRepository, TroupeRepository};
use App\Services\{EmailService, ReservationService};

class Tools
{
    private const ENTITIES = [
        'lieu' => [Lieu::class, LieuRepository::class],
        'troupe' => [Troupe::class, TroupeRepository::class],
        'piece' => [Piece::class, PieceRepository::class],
        'representation' => [Representation::class, RepresentationRepository::class],
        'programmation' => [Programmation::class, ProgrammationRepository::class],
    ];

    private static function fields(): array
    {
        $text = ['type' => 'string'];
        $optionalText = ['type' => ['string', 'null']];
        $optionalId = ['type' => ['integer', 'null'], 'minimum' => 1];
        return [
            'lieu' => ['nom' => $text, 'adresse' => $optionalText, 'plan_acces' => $optionalText],
            'troupe' => ['nom' => $text, 'email_contact' => $optionalText],
            'piece' => [
                'titre' => $text, 'auteur' => $optionalText, 'synopsis' => $optionalText, 'troupe_id' => $optionalId,
                'type' => $optionalText, 'duree_minutes' => $optionalId, 'age_minimum' => ['type' => 'integer', 'minimum' => 0],
                'affiche_vignette' => $optionalText,
            ],
            'representation' => [
                'piece_id' => ['type' => 'integer', 'minimum' => 1], 'lieu_id' => $optionalId,
                'date_debut' => $text, 'max_spectateurs' => ['type' => 'integer', 'minimum' => 1],
                'date_limite_reservation' => $optionalText, 'gratuit' => ['type' => 'boolean'], 'annulee' => ['type' => 'boolean'],
                'prix' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
                    'categorie' => $text, 'prix' => ['type' => 'number', 'minimum' => 0],
                ], 'required' => ['categorie', 'prix'], 'additionalProperties' => false]],
                'paiements' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => ['en_ligne', 'cb', 'cheque', 'especes']]],
            ],
            'programmation' => [
                'nom' => $text, 'date_debut' => $text, 'date_fin' => $text, 'affiche_vignette' => $optionalText,
                'representations' => ['type' => 'array', 'items' => ['type' => 'integer', 'minimum' => 1], 'uniqueItems' => true],
            ],
        ];
    }

    public static function definitions(): array
    {
        $required = [
            'lieu' => ['nom'], 'troupe' => ['nom'], 'piece' => ['titre'],
            'representation' => ['piece_id', 'date_debut', 'max_spectateurs'],
            'programmation' => ['nom', 'date_debut', 'date_fin'],
        ];
        $tools = [];
        foreach (self::fields() as $entity => $fields) {
            foreach (['list', 'get', 'create', 'update', 'delete'] as $action) {
                $properties = match ($action) {
                    'list' => [],
                    'get', 'delete' => ['id' => ['type' => 'integer', 'minimum' => 1]],
                    'create' => $fields,
                    'update' => ['id' => ['type' => 'integer', 'minimum' => 1]] + $fields,
                };
                $schema = ['type' => 'object', 'properties' => (object) $properties, 'additionalProperties' => false];
                $needed = match ($action) {
                    'get', 'update', 'delete' => ['id'],
                    'create' => $required[$entity],
                    default => [],
                };
                if ($needed) {
                    $schema['required'] = $needed;
                }
                $tools[] = ['name' => $entity . '_' . $action, 'description' => "$action : $entity", 'inputSchema' => $schema];
            }
        }
        $id = ['type' => 'integer', 'minimum' => 1];
        $uuid = ['type' => 'string'];
        foreach ([
            'reservation_create' => [[
                'representation_id' => $id, 'nom' => $uuid, 'prenom' => $uuid, 'email' => $uuid,
                'telephone' => ['type' => ['string', 'null']], 'source_decouverte' => ['type' => ['string', 'null']],
                'handicap_visuel_auditif' => ['type' => 'boolean'], 'handicap_moteur' => ['type' => 'boolean'],
                'places' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
                    'prix_id' => $id, 'quantite' => $id,
                ], 'required' => ['prix_id', 'quantite'], 'additionalProperties' => false]],
                'places_libre' => $id,
            ], ['representation_id', 'nom', 'prenom', 'email']],
            'reservation_list' => [['representation_id' => $id], ['representation_id']],
            'reservation_get' => [['id' => $uuid], ['id']],
            'reservation_confirmer' => [['id' => $uuid], ['id']],
            'reservation_annuler' => [['id' => $uuid], ['id']],
            'representation_annuler' => [['id' => $id, 'replacement_info' => ['type' => ['string', 'null']]], ['id']],
            'commentaire_list' => [['representation_id' => $id], ['representation_id']],
            'commentaire_create' => [[
                'representation_id' => $id, 'nom' => $uuid, 'commentaire' => $uuid,
                'note' => ['type' => ['integer', 'null'], 'minimum' => 1, 'maximum' => 5],
            ], ['representation_id', 'nom', 'commentaire']],
            'commentaire_valider' => [['id' => $id], ['id']],
            'commentaire_delete' => [['id' => $id], ['id']],
        ] as $name => [$properties, $requiredFields]) {
            $tools[] = ['name' => $name, 'description' => str_replace('_', ' ', $name),
                'inputSchema' => ['type' => 'object', 'properties' => (object) $properties,
                    'required' => $requiredFields, 'additionalProperties' => false]];
        }
        return $tools;
    }

    public function call(string $name, array $arguments): mixed
    {
        $definition = null;
        foreach (self::definitions() as $tool) {
            if ($tool['name'] === $name) {
                $definition = $tool;
                break;
            }
        }
        if ($definition === null) {
            throw new \InvalidArgumentException('Outil inconnu.');
        }
        $arguments = $this->validate((object) $arguments, $definition['inputSchema']);
        $pdo = \getDatabaseConnection();
        if (str_starts_with($name, 'reservation_') || str_starts_with($name, 'commentaire_') || $name === 'representation_annuler') {
            return $this->action($pdo, $name, $arguments);
        }
        [$entity, $operation] = explode('_', $name, 2);
        [$modelClass, $repositoryClass] = self::ENTITIES[$entity];
        $repo = new $repositoryClass($pdo);
        if ($operation === 'list') {
            return array_map(fn($item) => is_object($item) ? $item->toArray() : $item, $repo->findAll());
        }
        $id = $arguments['id'] ?? null;
        $existing = $id !== null ? $repo->findById($id) : null;
        if ($id !== null && $existing === null) {
            throw new \InvalidArgumentException('Élément introuvable.');
        }
        if ($operation === 'get') {
            return $this->details($entity, $repo, $existing->toArray());
        }
        if ($operation === 'delete') {
            $repo->delete($id);
            return ['deleted' => true];
        }
        $data = array_replace($existing?->toArray() ?? [], $arguments);
        $this->validateData($entity, $data);
        $model = $modelClass::fromArray($data);
        $pdo->beginTransaction();
        try {
            $saved = $repo->save($model);
            if ($entity === 'representation') {
                if (array_key_exists('prix', $arguments)) {
                    $repo->savePrix($saved->id, $arguments['prix']);
                }
                if (array_key_exists('paiements', $arguments)) {
                    $repo->savePaiements($saved->id, $arguments['paiements']);
                }
            } elseif ($entity === 'programmation' && array_key_exists('representations', $arguments)) {
                $repo->saveRepresentations($saved->id, $arguments['representations']);
            }
            $result = $this->details($entity, $repo, $saved->toArray());
            $pdo->commit();
            return $result;
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    private function details(string $entity, object $repo, array $data): array
    {
        if ($entity === 'representation') {
            $data['prix'] = $repo->getPrix($data['id']);
            $data['paiements'] = $repo->getPaiements($data['id']);
        } elseif ($entity === 'programmation') {
            $data['representations'] = $repo->getRepresentations($data['id']);
        }
        return $data;
    }

    private function validateData(string $entity, array $data): void
    {
        foreach (['nom', 'titre', 'date_debut', 'date_fin'] as $field) {
            if (isset($data[$field]) && trim($data[$field]) === '') {
                throw new \InvalidArgumentException("$field ne peut pas être vide.");
            }
        }
        if ($entity === 'troupe' && !empty($data['email_contact']) && !filter_var($data['email_contact'], FILTER_VALIDATE_EMAIL)) {
            throw new \InvalidArgumentException('Email invalide.');
        }
        foreach (['date_debut', 'date_fin', 'date_limite_reservation'] as $field) {
            if (isset($data[$field]) && strtotime($data[$field]) === false) {
                throw new \InvalidArgumentException("Date invalide : $field.");
            }
        }
        if ($entity === 'programmation' && strtotime($data['date_fin']) < strtotime($data['date_debut'])) {
            throw new \InvalidArgumentException('La date de fin précède la date de début.');
        }
        foreach ($data['prix'] ?? [] as $price) {
            if (trim($price['categorie']) === '') {
                throw new \InvalidArgumentException('La catégorie de prix est obligatoire.');
            }
        }
    }

    private function validate(mixed $value, array $schema): mixed
    {
        $types = (array) $schema['type'];
        $type = match (true) {
            is_object($value) => 'object', is_array($value) => 'array', is_string($value) => 'string',
            is_int($value) => 'integer', is_float($value) => 'number', is_bool($value) => 'boolean',
            $value === null => 'null', default => 'invalid',
        };
        if (!in_array($type, $types, true) && !($type === 'integer' && in_array('number', $types, true))) {
            throw new \InvalidArgumentException('Type de paramètre invalide.');
        }
        if ($type === 'object') {
            $value = (array) $value;
            $properties = (array) ($schema['properties'] ?? []);
            foreach ($schema['required'] ?? [] as $field) {
                if (!array_key_exists($field, $value)) {
                    throw new \InvalidArgumentException("Paramètre obligatoire : $field.");
                }
            }
            foreach ($value as $key => $item) {
                if (!isset($properties[$key])) {
                    throw new \InvalidArgumentException("Paramètre inconnu : $key.");
                }
                $value[$key] = $this->validate($item, $properties[$key]);
            }
        } elseif ($type === 'array') {
            foreach ($value as $key => $item) {
                $value[$key] = $this->validate($item, $schema['items']);
            }
            if (($schema['uniqueItems'] ?? false) && count(array_unique($value)) !== count($value)) {
                throw new \InvalidArgumentException('Les éléments doivent être uniques.');
            }
        } elseif (isset($schema['minimum']) && $value !== null && $value < $schema['minimum']) {
            throw new \InvalidArgumentException('Valeur trop petite.');
        } elseif (isset($schema['maximum']) && $value !== null && $value > $schema['maximum']) {
            throw new \InvalidArgumentException('Valeur trop grande.');
        }
        if (isset($schema['enum']) && !in_array($value, $schema['enum'], true)) {
            throw new \InvalidArgumentException('Valeur invalide.');
        }
        return $value;
    }

    private function action(\PDO $pdo, string $name, array $args): mixed
    {
        $reservations = new ReservationRepository($pdo);
        $representations = new RepresentationRepository($pdo);
        if (str_starts_with($name, 'commentaire_')) {
            $comments = new CommentaireRepository($pdo);
            if ($name === 'commentaire_list' || $name === 'commentaire_create') {
                if ($representations->findById($args['representation_id']) === null) {
                    throw new \InvalidArgumentException('Représentation introuvable.');
                }
                if ($name === 'commentaire_list') {
                    return array_map(fn($comment) => $comment->toArray(), $comments->findByRepresentationId($args['representation_id'], false));
                }
                if (trim($args['nom']) === '' || trim($args['commentaire']) === '') {
                    throw new \InvalidArgumentException('Nom et commentaire obligatoires.');
                }
                return $comments->save(new Commentaire(null, $args['representation_id'], $args['nom'], $args['note'] ?? null, $args['commentaire']))->toArray();
            }
            if ($name === 'commentaire_valider') {
                $comments->valider($args['id']);
                return ['valide' => true];
            }
            $comments->delete($args['id']);
            return ['deleted' => true];
        }
        if ($name === 'reservation_create') {
            if (trim($args['nom']) === '' || trim($args['prenom']) === '' || !filter_var($args['email'], FILTER_VALIDATE_EMAIL)) {
                throw new \InvalidArgumentException('Nom, prénom et email valide obligatoires.');
            }
            $representation = $representations->findById($args['representation_id']);
            if ($representation === null) {
                throw new \InvalidArgumentException('Représentation introuvable.');
            }
            $prices = array_column($representations->getPrix($args['representation_id']), null, 'id');
            $places = [];
            $seen = [];
            foreach ($args['places'] ?? [] as $place) {
                $priceId = $place['prix_id'];
                if (!isset($prices[$priceId]) || isset($seen[$priceId])) {
                    throw new \InvalidArgumentException('Tarif invalide ou dupliqué.');
                }
                $seen[$priceId] = true;
                $places[] = ['categorie' => $prices[$priceId]['categorie'], 'quantite' => $place['quantite'],
                    'prix_unitaire' => $prices[$priceId]['prix']];
            }
            if (!$places && $representation->gratuit && isset($args['places_libre'])) {
                $places[] = ['categorie' => 'Entrée libre', 'quantite' => $args['places_libre'], 'prix_unitaire' => 0];
            }
            if (!$places) {
                throw new \InvalidArgumentException('Veuillez sélectionner au moins une place.');
            }
            $pdo->beginTransaction();
            try {
                $lock = $pdo->prepare('SELECT id FROM representation WHERE id = :id FOR UPDATE');
                $lock->execute(['id' => $args['representation_id']]);
                $saved = (new ReservationService($reservations, $representations, new EmailService()))
                    ->creerReservation($args['representation_id'], $args, $places);
                $pdo->commit();
            } catch (\Throwable $e) {
                $pdo->rollBack();
                throw $e;
            }
            return $saved->toArray() + ['places' => $places];
        }
        if ($name === 'reservation_list') {
            if ($representations->findById($args['representation_id']) === null) {
                throw new \InvalidArgumentException('Représentation introuvable.');
            }
            return $reservations->findByRepresentationId($args['representation_id']);
        }
        if ($name === 'representation_annuler') {
            $details = $representations->findByIdWithDetails($args['id']);
            $representation = $representations->findById($args['id']);
            if ($details === null || $representation === null) {
                throw new \InvalidArgumentException('Représentation introuvable.');
            }
            $pdo->beginTransaction();
            try {
                $representation->annulee = true;
                $representations->save($representation);
                $cancelled = $reservations->cancelByRepresentationId($args['id']);
                $pdo->commit();
            } catch (\Throwable $e) {
                $pdo->rollBack();
                throw $e;
            }
            $email = new EmailService();
            foreach ($cancelled as $reservation) {
                $email->sendAnnulationRepresentation($reservation['email'], $reservation['prenom'] . ' ' . $reservation['nom'],
                    $details['piece_titre'], date('d/m/Y à H:i', strtotime($details['date_debut'])), $args['replacement_info'] ?? null);
            }
            return ['annulee' => true, 'reservations_annulees' => count($cancelled)];
        }
        if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $args['id'])) {
            throw new \InvalidArgumentException('Identifiant de réservation invalide.');
        }
        $reservation = $reservations->findById($args['id']);
        if ($reservation === null) {
            throw new \InvalidArgumentException('Réservation introuvable.');
        }
        if ($name === 'reservation_get') {
            return $reservation->toArray() + ['places' => $reservations->getPlaces($args['id'])];
        }
        if ($name === 'reservation_confirmer') {
            $reservations->updateStatut($args['id'], 'confirme');
        } else {
            (new ReservationService($reservations, $representations, new EmailService()))->annulerReservation($args['id']);
        }
        return ['statut' => $name === 'reservation_confirmer' ? 'confirme' : 'annule'];
    }
}
