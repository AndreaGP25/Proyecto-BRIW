<?php
// index.php - VERSIÓN SEGURA Y OPTIMIZADA
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/QueryParser.php';
require_once 'indexer.php';

// Variables de control
$ir_message = '';
$ir_error = '';
$resultadosIR = [];
$totalDocs = 0;
$queryInput = '';

if (isset($db_error) && $db_error) {
    $ir_error = $db_error;
} elseif ($conn) {
    $parser = new QueryParser($conn);
    // Obtener total de documentos
    $resN = $conn->query("SELECT COUNT(doc_id) AS N FROM documents");
    if ($resN) { 
        $totalDocs = $resN->fetch_assoc()["N"]; 
    }
} else {
    $ir_error = 'No se pudo establecer conexión con la base de datos.';
}

// ================================================================
// Lógica de Indicación
// ================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_FILES['file_upload'])) {
    $successCount = 0;
    foreach ($_FILES['file_upload']['error'] as $key => $error) {
        if ($error == UPLOAD_ERR_OK) {
            try {
                indexFile($conn, $_FILES['file_upload']['tmp_name'][$key], $_FILES['file_upload']['name'][$key]);
                $successCount++;
            } catch (Exception $e) {
                $ir_error .= "Error al indexar " . htmlspecialchars($_FILES['file_upload']['name'][$key]) . ": " . $e->getMessage() . "<br>";
            }
        }
    }
    
    if ($successCount > 0) {
        $ir_message = "Se indexaron $successCount archivo(s) correctamente.";
        // Actualizar total de documentos
        $resN = $conn->query("SELECT COUNT(doc_id) AS N FROM documents");
        if ($resN) { 
            $totalDocs = $resN->fetch_assoc()["N"]; 
        }
    }
}

// ================================================================
// Lógica de Búsqueda - VERSIÓN SEGURA
// ================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['query']) && !empty($_POST['query'])) {
    $queryInput = $_POST['query'];
    
    try {
        $queryTerms = $parser->getIRTerms($queryInput);
        $phrases = $parser->extractPhrases($queryInput);
        
        if ($totalDocs > 0 && !empty($queryTerms)) {
            // PREPARED STATEMENTS para seguridad
            $placeholders = str_repeat('?,', count($queryTerms) - 1) . '?';
            $types = str_repeat('s', count($queryTerms));
            
            // Consulta principal con prepared statements
            $sql = "SELECT p.doc_id, p.term_id, p.term_frequency, p.snippet, p.positions,
                           d.file_name, d.file_path, d.total_terms, dict.doc_count, dict.term_index
                    FROM postings p
                    JOIN documents d ON p.doc_id = d.doc_id
                    JOIN dictionary dict ON p.term_id = dict.term_id
                    WHERE dict.term_index IN ($placeholders)";
            
            $stmt = $conn->prepare($sql);
            $stmt->bind_param($types, ...$queryTerms);
            $stmt->execute();
            $resIR = $stmt->get_result();
            $postingsData = [];
            
            if ($resIR) {
                while ($row = $resIR->fetch_assoc()) {
                    $docId = $row['doc_id'];
                    $term = $row['term_index'];
                    
                    if (!isset($postingsData[$docId])) {
                        $postingsData[$docId] = [
                            'file_name' => $row['file_name'],
                            'file_path' => $row['file_path'],
                            'total_terms' => $row['total_terms'],
                            'matches' => [],
                            'snippet' => $row['snippet']
                        ];
                    }
                    $postingsData[$docId]['matches'][$term] = $row;
                }
            }
            $stmt->close();
            
            // 2. Cálculos de Similitud Coseno
            $docScores = [];
            $queryVector = [];
            
            // Obtener datos del diccionario con prepared statements
            $dictSql = "SELECT term_id, doc_count, term_index FROM dictionary WHERE term_index IN ($placeholders)";
            $dictStmt = $conn->prepare($dictSql);
            $dictStmt->bind_param($types, ...$queryTerms);
            $dictStmt->execute();
            $dictTerms = $dictStmt->get_result()->fetch_all(MYSQLI_ASSOC);
            $dictStmt->close();
            
            $queryMagnitudeSq = 0;
            foreach ($dictTerms as $termData) {
                $termId = $termData['term_id'];
                $df = $termData['doc_count'];
                $idf = $df > 0 ? log($totalDocs / $df) : 0;
                $queryVector[$termId] = 1 * $idf;
                $queryMagnitudeSq += pow($queryVector[$termId], 2);
            }
            $queryMagnitude = sqrt($queryMagnitudeSq);
            
            // Calcular similitud para cada documento
            foreach ($postingsData as $docId => $docData) {
                $similarity = 0;
                $docMagnitudeSq = 0;
                
                foreach ($docData['matches'] as $term => $match) {
                    $termId = $match['term_id'];
                    
                    // Cálculo de tf-idf para el documento
                    $tf = $match['term_frequency'] / $docData['total_terms'];
                    $idf = $match['doc_count'] > 0 ? log($totalDocs / $match['doc_count']) : 0;
                    $docWeight = $tf * $idf;
                    
                    if (isset($queryVector[$termId])) {
                        $similarity += $docWeight * $queryVector[$termId];
                    }
                    
                    $docMagnitudeSq += pow($docWeight, 2);
                }
                
                $docMagnitude = sqrt($docMagnitudeSq);
                
                if ($docMagnitude > 0 && $queryMagnitude > 0) {
                    $cosineSimilarity = $similarity / ($docMagnitude * $queryMagnitude);
                    
                    // Verificar CADENAS
                    $validForAllPhrases = true;
                    foreach ($phrases as $phraseData) {
                        if (!$parser->verifyPhrase($phraseData['terms'], $docData['matches'])) {
                            $validForAllPhrases = false;
                            break;
                        }
                    }
                    
                    if ($validForAllPhrases) {
                        // Encontrar el mejor snippet (del término con mayor tf-idf)
                        $bestSnippet = $docData['snippet'];
                        $bestScore = 0;
                        
                        foreach ($docData['matches'] as $term => $match) {
                            $tf = $match['term_frequency'] / $docData['total_terms'];
                            $idf = $match['doc_count'] > 0 ? log($totalDocs / $match['doc_count']) : 0;
                            $termScore = $tf * $idf;
                            
                            if ($termScore > $bestScore) {
                                $bestScore = $termScore;
                                $bestSnippet = $match['snippet'];
                            }
                        }
                        
                        $docScores[$docId] = [
                            'score' => $cosineSimilarity,
                            'data' => $docData,
                            'best_snippet' => $bestSnippet
                        ];
                    }
                }
            }
            
            // Ordenar resultados
            uasort($docScores, function($a, $b) {
                return $b['score'] <=> $a['score'];
            });
            
            foreach ($docScores as $scoreData) {
                $resultadosIR[] = [
                    'file_name' => $scoreData['data']['file_name'],
                    'file_path' => $scoreData['data']['file_path'],
                    'snippet' => $scoreData['best_snippet'],
                    'similitud_coseno' => $scoreData['score']
                ];
            }
        }
    } catch (Exception $e) {
        $ir_error = "Error en la búsqueda: " . $e->getMessage();
    }
}
?>

<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Módulo de Indización y Búsqueda IR</title>
    <link rel="stylesheet" href="styles.css">
</head>
<body>
    <div class="container">
        <h1>Módulo de Indización y Búsqueda IR</h1>
        
        <div class="form-group">
            <h2>1. Indicación de Archivos de Texto</h2>
            <?php if ($ir_message): ?> 
                <div class="success-message"><?=$ir_message?></div>
            <?php endif; ?>
            
            <?php if ($ir_error): ?> 
                <div class="error"><?=$ir_error?></div>
            <?php endif; ?>
            
            <form action="index.php" method="post" enctype="multipart/form-data">
                <label for="file_upload">Seleccionar Archivos de Texto Plano (.txt):</label>
                <input type="file" name="file_upload[]" id="file_upload" multiple accept=".txt" required>
                <button type="submit">Generar Índices</button>
            </form>
        </div>
        
        <hr>
        
        <div class="form-group">
            <h2>2. Búsqueda en el Índice Invertido</h2>
            <p style="text-align: center; color: #5a5a5a; font-size: 0.95rem;">
                Total de Documentos Indexados (N): <strong><?php echo $totalDocs; ?></strong>
            </p>
            <form action="index.php" method="post" id="search-form">
                <input type="text" name="query" placeholder="Consulta (Ej: Papas AND PATRON(chi) OR CADENA(frase exacta))" value="<?= htmlspecialchars($queryInput) ?>">
                <button type="submit">Buscar</button>
            </form>
        </div>
        
        <?php if (!empty($resultadosIR)): ?>
            <h2>Resultados de Búsqueda (Ordenados por Relevancia tf-idf)</h2>
            <table>
                <tr>
                    <th>Archivo</th>
                    <th>Fragmento de Texto</th>
                    <th>Similitud Coseno</th>
                    <th>Descarga</th>
                </tr>
                <?php foreach ($resultadosIR as $doc): ?>
                <tr>
                    <td><?= htmlspecialchars($doc['file_name']) ?></td>
                    <td><?= htmlspecialchars($doc['snippet']) ?></td>
                    <td><?= number_format($doc['similitud_coseno'], 4) ?></td>
                    <td><a href="<?= htmlspecialchars($doc['file_path']) ?>" class="download-link" download>Descargar</a></td>
                </tr>
                <?php endforeach; ?>
            </table>
        
        <?php elseif($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['query']) && !empty($_POST['query'])): ?>
            <p>No se encontraron documentos relevantes para la consulta: <strong><?= htmlspecialchars($_POST['query']) ?></strong></p>
        <?php endif; ?>
    </div>
</body>
</html>