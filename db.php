<?php 
// db.php 
// Configuración de la conexión a la base de datos 
$servername = "localhost"; // Servidor de la base de datos (localhost para XAMPP) 
$username = "root";        
$password = "";            
// Usuario por defecto en XAMPP 
// Contraseña por defecto (vacía en XAMPP) 
$dbname = "northwind";     // Nombre de la base de datos 
// Crear la conexión y exponerla globalmente 
$conn = @new mysqli($servername, $username, $password, $dbname); 
$db_error = ''; 
if ($conn->connect_error) { 
$db_error = "Conexión fallida: " . $conn->connect_error; 
$conn = null; 
} 
?> 