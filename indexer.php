<?php
// Contiene la lógica para pre-procesamiento de texto y construcción del índice invertido

/**
 * Normaliza el texto: a minúsculas y elimina la mayoría de la puntuación.
 * @param string $text Contenido del archivo.
 * @return string Texto normalizado.
 */
function normalize($text) {
    // Convierte a minúsculas
    $text = mb_strtolower($text, 'UTF-8');
    
    // Elimina caracteres que no sean letras, números o espacios
    $text = preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $text);
    
    // Reemplaza múltiples espacios por uno solo
    $text = preg_replace('/\s+/', ' ', $text);
    
    return trim($text);
}

/**
 * Indexa un único archivo de texto plano en la base de datos.
 * @param mysqli $conn Conexión a la base de datos.
 * @param string $filePath Ruta temporal del archivo subido.
 * @param string $fileName Nombre original del archivo.
 */
function indexFile($conn, $filePath, $fileName) {
    // Directorio donde se guardarán los archivos (debe existir o crearse)
    $uploadDir = 'uploaded_files/';
    
    // 1. Guardar y Registrar Documento
    if (!is_dir($uploadDir)) { 
        mkdir($uploadDir, 0777, true); 
    }
    
    $destination = $uploadDir . $fileName;
    
    // Verificar si el archivo ya existe
    if (file_exists($destination)) {
        throw new Exception("El archivo '$fileName' ya ha sido indexado. Elimínelo del servidor si desea re-indexar.");
    }
    
    if (!move_uploaded_file($filePath, $destination)) {
        throw new Exception("Error al mover el archivo a la carpeta de destino.");
    }
    
    // Validar que sea archivo de texto
    $mimeType = mime_content_type($destination);
    if (!in_array($mimeType, ['text/plain', 'application/octet-stream'])) {
        unlink($destination);
        throw new Exception("El archivo '$fileName' no es un archivo de texto válido.");
    }
    
    $fileContent = file_get_contents($destination);
    $normalizedContent = normalize($fileContent);
    $terms = explode(' ', $normalizedContent);
    $terms = array_filter($terms); // Eliminar términos vacíos después de la normalización
    
    if (empty($terms)) {
        unlink($destination);
        throw new Exception("El archivo está vacío después de la normalización.");
    }
    
    // Registrar en documents
    $totalTerms = count($terms);
    $normalizedFullText = normalize($fileContent); // Guardar el texto completo normalizado
    $stmt = $conn->prepare("INSERT INTO documents (file_name, file_path, total_terms, normalized_text) VALUES (?, ?, ?, ?)");
    $stmt->bind_param("ssis", $fileName, $destination, $totalTerms, $normalizedFullText);
    $stmt->execute();
    $docId = $conn->insert_id;
    $stmt->close();
    
    // Contadores para el índice
    $termPositions = []; // Almacena {term => [pos1, pos2, ...]}
    $termFrequency = []; // Almacena {term => tf}
    $ngramsPositions = []; // Para PATRON: Almacena posiciones de n-gramas
    $phrasesPositions = []; // Para CADENA: Almacena posiciones de frases
    
    // 1. Tokenización y recolección de posiciones/frecuencias para términos individuales
    $position = 1;
    foreach ($terms as $term) {
        if (empty($term)) continue;
        
        if (!isset($termPositions[$term])) {
            $termPositions[$term] = [];
            $termFrequency[$term] = 0;
        }
        
        $termPositions[$term][] = $position;
        $termFrequency[$term]++;
        $position++;
    }
    
    // No necesitamos indexar n-gramas para PATRON
    // ya que buscaremos directamente en el diccionario
    
    // 3. Indexar frases para CADENA (ventanas de 2 a 4 palabras)
    $phraseLength = 4; // Máximo número de palabras en una frase
    for ($i = 0; $i < count($terms); $i++) {
        for ($len = 2; $len <= $phraseLength && ($i + $len) <= count($terms); $len++) {
            $phrase = implode(' ', array_slice($terms, $i, $len));
            if (!isset($phrasesPositions[$phrase])) {
                $phrasesPositions[$phrase] = [];
            }
            $phrasesPositions[$phrase][] = $i + 1; // Posición inicial de la frase
        }
    }
    
    // 4. Construir Diccionario y Postings
    // 4.1 Primero los términos normales
    foreach ($termPositions as $term => $positions) {
        $termId = 0;
        
        // Buscar/Crear término en dictionary (Usamos transacciones para atomicidad)
        $conn->begin_transaction();
        
        $stmt = $conn->prepare("SELECT term_id FROM dictionary WHERE term_index = ?");
        $stmt->bind_param("s", $term);
        $stmt->execute();
        $res = $stmt->get_result();
        $dictRow = $res->fetch_assoc();
        $stmt->close();
        
        $tf = $termFrequency[$term];
        
        if ($dictRow) {
            $termId = $dictRow['term_id'];
        } else {
            // Insertar nuevo término
            $stmt = $conn->prepare("INSERT INTO dictionary (term_index, doc_count, total_frequency) VALUES (?, 0, 0)");
            $stmt->bind_param("s", $term);
            $stmt->execute();
            $termId = $conn->insert_id;
            $stmt->close();
        }
        
        // Crear Snippet (50 caracteres alrededor de la primera aparición)
        $termLower = mb_strtolower($term, 'UTF-8');
        $contentLower = mb_strtolower($fileContent, 'UTF-8');
        $charPos = mb_strpos($contentLower, $termLower);
        $snippet = '...';
        
        if ($charPos !== false) {
            $start = max(0, $charPos - 25);
            $snippet = trim(mb_substr($fileContent, $start, 50, 'UTF-8'));
            $snippet = str_replace(array("\n", "\r"), ' ', $snippet) . '...';
        }
        
        // Insertar en postings
        $positionsJson = json_encode($positions);
        $stmt = $conn->prepare("INSERT INTO postings (term_id, doc_id, term_frequency, snippet, positions) VALUES (?, ?, ?, ?, ?)");
        $stmt->bind_param("iiiss", $termId, $docId, $tf, $snippet, $positionsJson);
        $stmt->execute();
        $stmt->close();
        
        // 3. Actualizar Diccionario con las métricas (df y total_frequency)
        $stmt = $conn->prepare("UPDATE dictionary SET doc_count = doc_count + 1, total_frequency = total_frequency + ? WHERE term_id = ?");
        $stmt->bind_param("ii", $tf, $termId);
        $stmt->execute();
        $stmt->close();
        
        $conn->commit();
    }
    
}
?>