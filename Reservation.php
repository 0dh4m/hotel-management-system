<?php
class Reservation {
    private $conn;
    private $table_name = "reservations";

    public $id_reservation;
    public $id_client;
    public $id_chambre;
    public $date_arrivee;
    public $date_depart;
    public $montant_total;
    public $statut_reservation;

    private const STATUTS = ['Confirmée', 'Terminée', 'Annulée'];

    public function __construct($db) {
        $this->conn = $db;
    }

    public function create() {
        $datetime1 = new DateTime($this->date_arrivee);
        $datetime2 = new DateTime($this->date_depart);
        $interval = $datetime1->diff($datetime2);
        $nb_nuits = $interval->days;
        if($nb_nuits <= 0) $nb_nuits = 1;

        // Reject invalid or overlapping stays for the same room.
        if ($datetime2 <= $datetime1) {
            return false;
        }

        $query_conflict = "SELECT COUNT(*) FROM " . $this->table_name . "
                           WHERE id_chambre = :id_chambre
                             AND statut_reservation NOT IN ('Annulée', 'Terminée')
                             AND date_arrivee < :date_depart
                             AND date_depart > :date_arrivee";
        $stmt_conflict = $this->conn->prepare($query_conflict);
        $stmt_conflict->bindParam(":id_chambre", $this->id_chambre);
        $stmt_conflict->bindParam(":date_depart", $this->date_depart);
        $stmt_conflict->bindParam(":date_arrivee", $this->date_arrivee);
        $stmt_conflict->execute();
        if ((int)$stmt_conflict->fetchColumn() > 0) {
            return false;
        }

        $query_prix = "SELECT prix_nuit FROM chambres WHERE id_chambre = :id_chambre LIMIT 1";
        $stmt_prix = $this->conn->prepare($query_prix);
        $stmt_prix->bindParam(":id_chambre", $this->id_chambre);
        $stmt_prix->execute();
        $row = $stmt_prix->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return false;
        }
        $prix_nuit = $row['prix_nuit'];

        $this->montant_total = $nb_nuits * $prix_nuit;

        try {
            $this->conn->beginTransaction();

            $query = "INSERT INTO " . $this->table_name . " 
                      SET id_client=:id_client, id_chambre=:id_chambre, 
                          date_arrivee=:date_arrivee, date_depart=:date_depart, 
                          montant_total=:montant_total";
            $stmt = $this->conn->prepare($query);
            $stmt->bindParam(":id_client", $this->id_client);
            $stmt->bindParam(":id_chambre", $this->id_chambre);
            $stmt->bindParam(":date_arrivee", $this->date_arrivee);
            $stmt->bindParam(":date_depart", $this->date_depart);
            $stmt->bindParam(":montant_total", $this->montant_total);
            $stmt->execute();

            $query_update_chambre = "UPDATE chambres SET statut = 'Occupée' WHERE id_chambre = :id_chambre";
            $stmt_update = $this->conn->prepare($query_update_chambre);
            $stmt_update->bindParam(":id_chambre", $this->id_chambre);
            $stmt_update->execute();

            $this->conn->commit();
            return true;
        } catch (Exception $e) {
            if ($this->conn->inTransaction()) {
                $this->conn->rollBack();
            }
            return false;
        }
    }

    public function readAll() {
        $query = "SELECT r.*, c.nom_complet, ch.numero_chambre 
                  FROM " . $this->table_name . " r
                  INNER JOIN clients c ON r.id_client = c.id_client
                  INNER JOIN chambres ch ON r.id_chambre = ch.id_chambre
                  ORDER BY r.date_arrivee DESC";
                  
        $stmt = $this->conn->prepare($query);
        $stmt->execute();
        return $stmt;
    }

    /** Close a confirmed stay and free its room. */
    public function checkout($id_res) {
        return $this->changerStatut($id_res, 'Terminée', true);
    }

    public function updateStatut($id_res, $nouveau_statut) {
        return $this->changerStatut($id_res, $nouveau_statut, false);
    }

    private function changerStatut($id_res, $nouveau_statut, $confirmee_seulement) {
        if (!in_array($nouveau_statut, self::STATUTS, true)) {
            return false;
        }

        try {
            $this->conn->beginTransaction();

            $stmt = $this->conn->prepare("SELECT id_chambre, statut_reservation FROM " . $this->table_name . "
                                          WHERE id_reservation = :id FOR UPDATE");
            $stmt->execute([':id' => $id_res]);
            $reservation = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$reservation || ($confirmee_seulement && $reservation['statut_reservation'] !== 'Confirmée')) {
                $this->conn->rollBack();
                return false;
            }

            $stmt = $this->conn->prepare("UPDATE " . $this->table_name . " SET statut_reservation = :statut WHERE id_reservation = :id");
            $stmt->execute([':statut' => $nouveau_statut, ':id' => $id_res]);

            if ($nouveau_statut !== 'Confirmée') {
                $stmt = $this->conn->prepare("UPDATE chambres SET statut = 'Disponible' WHERE id_chambre = :id");
                $stmt->execute([':id' => $reservation['id_chambre']]);
            }

            $this->conn->commit();
            return true;
        } catch (Exception $e) {
            if ($this->conn->inTransaction()) {
                $this->conn->rollBack();
            }
            return false;
        }
    }
}
?>
