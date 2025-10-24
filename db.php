<?php
// db.php - VERSIÓN CORREGIDA
$host = 'localhost';
$user = 'root';
$password = '';
$database = 'motor_busqueda_ir'; // Tu nombre preferido
$db_error = '';

try {
    // Primero intentar conexión sin base de datos
    $conn = new mysqli($host, $user, $password);
    
    if ($conn->connect_error) {
        throw new Exception("Error de conexión MySQL: " . $conn->connect_error);
    }
    
    // Verificar si la base de datos existe, si no, crearla
    $result = $conn->query("SHOW DATABASES LIKE '$database'");
    if ($result->num_rows == 0) {
        // Crear la base de datos
        if (!$conn->query("CREATE DATABASE $database")) {
            throw new Exception("Error creando base de datos: " . $conn->error);
        }
    }
    
    // Seleccionar la base de datos
    if (!$conn->select_db($database)) {
        throw new Exception("Error seleccionando base de datos: " . $conn->error);
    }
    
    // Verificar y crear tablas si no existen
    $tablasNecesarias = ['documents', 'dictionary', 'postings'];
    $result = $conn->query("SHOW TABLES");
    $tablasExistentes = [];
    
    while ($row = $result->fetch_array()) {
        $tablasExistentes[] = $row[0];
    }
    
    // Crear tablas faltantes
    foreach ($tablasNecesarias as $tabla) {
        if (!in_array($tabla, $tablasExistentes)) {
            crearTablas($conn);
            break;
        }
    }
    
    $conn->set_charset("utf8mb4");
    
} catch (Exception $e) {
    $db_error = $e->getMessage();
    $conn = null;
}

/**
 * Función para crear todas las tablas necesarias
 */
function crearTablas($conn) {
    $sqls = [
        "CREATE TABLE IF NOT EXISTS documents (
            doc_id INT AUTO_INCREMENT PRIMARY KEY,
            file_name VARCHAR(255) NOT NULL,
            file_path VARCHAR(500) NOT NULL,
            total_terms INT NOT NULL,
            uploaded_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            normalized_text LONGTEXT
        ) ENGINE=InnoDB",
        
        "CREATE TABLE IF NOT EXISTS dictionary (
            term_id INT AUTO_INCREMENT PRIMARY KEY,
            term_index VARCHAR(255) NOT NULL UNIQUE,
            doc_count INT NOT NULL DEFAULT 0,
            total_frequency INT NOT NULL DEFAULT 0
        ) ENGINE=InnoDB",
        
        "CREATE TABLE IF NOT EXISTS postings (
            posting_id INT AUTO_INCREMENT PRIMARY KEY,
            term_id INT NOT NULL,
            doc_id INT NOT NULL,
            term_frequency INT NOT NULL,
            snippet VARCHAR(100),
            positions JSON,
            FOREIGN KEY (term_id) REFERENCES dictionary(term_id) ON DELETE CASCADE,
            FOREIGN KEY (doc_id) REFERENCES documents(doc_id) ON DELETE CASCADE,
            INDEX idx_term_id (term_id),
            INDEX idx_doc_id (doc_id)
        ) ENGINE=InnoDB"
    ];
    
    foreach ($sqls as $sql) {
        if (!$conn->query($sql)) {
            throw new Exception("Error creando tabla: " . $conn->error);
        }
    }
}
?>