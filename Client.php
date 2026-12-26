<?php
class Client {
    private $conn;
    private $table_name = "clients";

    public $id_client;
    public $nom_complet;
    public $cin;
    public $telephone;
    public $email;

    public function __construct($db) {
        $this->conn = $db;
    }

    public function create() {
        $query = "INSERT INTO " . $this->table_name . " 
                  SET nom_complet=:nom, cin=:cin, telephone=:telephone, email=:email";
        
        $stmt = $this->conn->prepare($query);

        $this->nom_complet = trim(strip_tags((string) $this->nom_complet));
        $this->cin = trim(strip_tags((string) $this->cin));
        $this->telephone = trim(strip_tags((string) $this->telephone));
        $this->email = trim(strip_tags((string) $this->email));

        $stmt->bindParam(":nom", $this->nom_complet);
        $stmt->bindParam(":cin", $this->cin);
        $stmt->bindParam(":telephone", $this->telephone);
        $stmt->bindParam(":email", $this->email);

        try {
            return $stmt->execute();
        } catch (PDOException $e) {
            return false; // e.g. duplicate CIN
        }
    }

    public function update() {
        $query = "UPDATE " . $this->table_name . "
                  SET nom_complet=:nom, cin=:cin, telephone=:telephone, email=:email
                  WHERE id_client=:id";

        $stmt = $this->conn->prepare($query);

        $this->nom_complet = trim(strip_tags((string) $this->nom_complet));
        $this->cin = trim(strip_tags((string) $this->cin));
        $this->telephone = trim(strip_tags((string) $this->telephone));
        $this->email = trim(strip_tags((string) $this->email));

        $stmt->bindParam(":nom", $this->nom_complet);
        $stmt->bindParam(":cin", $this->cin);
        $stmt->bindParam(":telephone", $this->telephone);
        $stmt->bindParam(":email", $this->email);
        $stmt->bindParam(":id", $this->id_client);

        try {
            return $stmt->execute();
        } catch (PDOException $e) {
            return false; // e.g. duplicate CIN
        }
    }

    public function readAll() {
        $query = "SELECT * FROM " . $this->table_name . " ORDER BY nom_complet ASC";
        $stmt = $this->conn->prepare($query);
        $stmt->execute();
        return $stmt;
    }
}
?>