<?php
// includes/db.php

// Database configuration for XAMPP
$host = 'localhost';
$dbname = 'novatech_db';
$username = 'root';
$password = '';

try {
    $pdo = new PDO("mysql:host=$host;dbname=$dbname;charset=utf8mb4", $username, $password);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    error_log("Database connection successful");
} catch (PDOException $e) {
    error_log("Database connection failed: " . $e->getMessage());
    die("Database connection failed: " . $e->getMessage());
}

// ===== ADDED FOR CONTENT DEVELOPER COMPATIBILITY =====
// Database class wrapper for models compatibility
class Database {
    private static $connection = null;
    
    public function __construct() {
        // Constructor doesn't need to do anything
        // Connection is already created above
    }
    
    public function getConnection() {
        global $pdo;
        
        // Return the existing PDO connection
        if ($pdo instanceof PDO) {
            return $pdo;
        }
        
        // Fallback: create new connection if needed
        try {
            $host = 'localhost';
            $dbname = 'novatech_db';
            $username = 'root';
            $password = '';
            
            $pdo = new PDO("mysql:host=$host;dbname=$dbname;charset=utf8mb4", $username, $password);
            $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
            
            return $pdo;
        } catch (PDOException $e) {
            error_log("Database reconnection failed: " . $e->getMessage());
            throw $e;
        }
    }
}
// ===== END OF ADDITIONS =====

?>