<?php
// indexer.php - VERSIÓN OPTIMIZADA
/**
 * Normaliza el texto: a minúsculas y elimina la mayoría de la puntuación.
 */
function normalize($text) {
    $text = mb_strtolower($text, 'UTF-8');
    $text = preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $text);
    $text = preg_replace('/\s+/', ' ', $text);
    return trim($text);
}

/**
 * Indexa un único archivo de texto plano en la base de datos - OPTIMIZADO
 */
function indexFile($conn, $filePath, $fileName) {
    $uploadDir = 'uploaded_files/';
    
    // 1. Guardar y Registrar Documento
    if (!is_dir($uploadDir)) { 
        mkdir($uploadDir, 0777, true); 
    }
    
    $destination = $uploadDir . $fileName;
    
    if (file_exists($destination)) {
        throw new Exception("El archivo '$fileName' ya ha sido indexado.");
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
    $terms = array_filter($terms);
    
    if (empty($terms)) {
        unlink($destination);
        throw new Exception("El archivo está vacío después de la normalización.");
    }
    
    // INICIAR UNA SOLA TRANSACCIÓN para todo el documento
    $conn->begin_transaction();
    
    try {
        // Registrar en documents
        $totalTerms = count($terms);
        $stmt = $conn->prepare("INSERT INTO documents (file_name, file_path, total_terms) VALUES (?, ?, ?)");
        $stmt->bind_param("ssi", $fileName, $destination, $totalTerms);
        $stmt->execute();
        $docId = $conn->insert_id;
        $stmt->close();
        
        // Contadores para el índice
        $termPositions = [];
        $termFrequency = [];
        $termSnippets = [];
        
        // Tokenización y recolección de posiciones/frecuencias
        $position = 1;
        foreach ($terms as $term) {
            if (empty($term)) continue;
            
            if (!isset($termPositions[$term])) {
                $termPositions[$term] = [];
                $termFrequency[$term] = 0;
            }
            
            $termPositions[$term][] = $position;
            $termFrequency[$term]++;
            
            // Calcular snippet solo para la primera ocurrencia
            if (!isset($termSnippets[$term])) {
                $termLower = mb_strtolower($term, 'UTF-8');
                $contentLower = mb_strtolower($fileContent, 'UTF-8');
                $charPos = mb_strpos($contentLower, $termLower);
                
                if ($charPos !== false) {
                    $start = max(0, $charPos - 25);
                    $snippet = trim(mb_substr($fileContent, $start, 50, 'UTF-8'));
                    $termSnippets[$term] = str_replace(["\n", "\r"], ' ', $snippet) . '...';
                } else {
                    $termSnippets[$term] = '...';
                }
            }
            
            $position++;
        }
        
        // Preparar statements para inserción masiva
        $dictSelectStmt = $conn->prepare("SELECT term_id FROM dictionary WHERE term_index = ?");
        $dictInsertStmt = $conn->prepare("INSERT INTO dictionary (term_index, doc_count, total_frequency) VALUES (?, 0, 0)");
        $postingStmt = $conn->prepare("INSERT INTO postings (term_id, doc_id, term_frequency, snippet, positions) VALUES (?, ?, ?, ?, ?)");
        $dictUpdateStmt = $conn->prepare("UPDATE dictionary SET doc_count = doc_count + 1, total_frequency = total_frequency + ? WHERE term_id = ?");
        
        // 2. Construir Diccionario y Postings de manera eficiente
        foreach ($termPositions as $term => $positions) {
            $termId = 0;
            $tf = $termFrequency[$term];
            
            // Buscar/Crear término en dictionary
            $dictSelectStmt->bind_param("s", $term);
            $dictSelectStmt->execute();
            $res = $dictSelectStmt->get_result();
            $dictRow = $res->fetch_assoc();
            
            if ($dictRow) {
                $termId = $dictRow['term_id'];
            } else {
                // Insertar nuevo término
                $dictInsertStmt->bind_param("s", $term);
                $dictInsertStmt->execute();
                $termId = $conn->insert_id;
            }
            
            // Insertar en postings
            $positionsJson = json_encode($positions);
            $snippet = $termSnippets[$term] ?? '...';
            $postingStmt->bind_param("iiiss", $termId, $docId, $tf, $snippet, $positionsJson);
            $postingStmt->execute();
            
            // Actualizar diccionario
            $dictUpdateStmt->bind_param("ii", $tf, $termId);
            $dictUpdateStmt->execute();
        }
        
        // Cerrar statements
        $dictSelectStmt->close();
        $dictInsertStmt->close();
        $postingStmt->close();
        $dictUpdateStmt->close();
        
        // CONFIRMAR TRANSACCIÓN
        $conn->commit();
        
    } catch (Exception $e) {
        // REVERTIR en caso de error
        $conn->rollback();
        if (file_exists($destination)) {
            unlink($destination);
        }
        throw $e;
    }
}
?>