<?php
// index.php
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/QueryParser.php';
require_once 'indexer.php'; // Script con la lógica de indización

// Variables de control y estado
$ir_message = '';
$ir_error = '';
$resultadosIR = [];
$totalDocs = 0;
$queryInput = '';

if (isset($db_error) && $db_error) {
    $ir_error = $db_error;
} elseif ($conn) {
    $parser = new QueryParser($conn);
    // Obtener N (Total de documentos) para el cálculo de IDF
    $resN = $conn->query("SELECT COUNT(doc_id) AS N FROM documents");
    if ($resN) { 
        $totalDocs = $resN->fetch_assoc()["N"]; 
    }
} else {
    $ir_error = 'No se pudo establecer conexión con la base de datos.';
}

// ================================================================
// Lógica de Indicación (Carga de Archivos)
// ================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_FILES['file_upload'])) {
    $successCount = 0;
    foreach ($_FILES['file_upload']['error'] as $key => $error) {
        if ($error == UPLOAD_ERR_OK) {
            try {
                // Llama a la función de indexer.php
                indexFile($conn, $_FILES['file_upload']['tmp_name'][$key], $_FILES['file_upload']['name'][$key]);
                $successCount++;
            } catch (Exception $e) {
                $ir_error .= "Error al indexar archivo " . htmlspecialchars($_FILES['file_upload']['name'][$key]) . ". " . $e->getMessage() . "<br>";
            }
        }
    }
    
    if ($successCount > 0) {
        $ir_message = "Se indexaron $successCount archivo(s) correctamente.";
        // Vuelve a calcular el total de documentos
        $resN = $conn->query("SELECT COUNT(doc_id) AS N FROM documents");
        if ($resN) { 
            $totalDocs = $resN->fetch_assoc()["N"]; 
        }
    }
}

// ---
// Lógica de Búsqueda (IR) y Relevancia - CORREGIDA
// ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['query']) && !empty($_POST['query'])) {
    $queryInput = $_POST['query'];
    $queryTerms = $parser->getIRTerms($queryInput);
    
    // Extraer CADENAS para verificación posterior - CORREGIDO
    $phrases = $parser->extractPhrases($queryInput);
    
    if ($totalDocs > 0 && !empty($queryTerms)) {
        // Convertir términos a una lista de cadenas para la subconsulta SQL
        $termList = array_map(function($t) use ($conn) { 
            return "'" . $conn->real_escape_string($t) . "'"; 
        }, $queryTerms);
        $termStr = implode(',', $termList);
        
        // SQL: Obtiene toda la información necesaria para el cálculo de tf-idf y las posiciones
        $sql = "SELECT p.doc_id, p.term_id, p.term_frequency, p.snippet, p.positions,
                       d.file_name, d.file_path, d.total_terms, dict.doc_count, dict.term_index
                FROM postings p
                JOIN documents d ON p.doc_id = d.doc_id
                JOIN dictionary dict ON p.term_id = dict.term_id
                WHERE dict.term_index IN ($termStr)";
        
        $resIR = $conn->query($sql);
        $postingsData = [];
        
        if ($resIR) {
            while ($row = $resIR->fetch_assoc()) {
                $docId = $row['doc_id'];
                $term = $row['term_index'];
                
                // Agrupando datos por documento y término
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
        
        // 2. Cálculos de Similitud Coseno (tf-idf)
        $docScores = [];
        $queryVector = [];
        
        // a) Calcular pesos y magnitud de la consulta (Q)
        // Se asume un tf=1 para la consulta.
        $resDict = $conn->query("SELECT term_id, doc_count, term_index FROM dictionary WHERE term_index IN ($termStr)");
        $dictTerms = [];
        if ($resDict) { 
            $dictTerms = $resDict->fetch_all(MYSQLI_ASSOC); 
        }
        
        $queryMagnitudeSq = 0;
        foreach ($dictTerms as $termData) {
            $termId = $termData['term_id'];
            $df = $termData['doc_count'];
            $idf = $df > 0 ? log($totalDocs / $df) : 0;
            $queryVector[$termId] = 1 * $idf;
            $queryMagnitudeSq += pow($queryVector[$termId], 2);
        }
        $queryMagnitude = sqrt($queryMagnitudeSq);
        
        // b) Calcular Similitud Coseno para cada documento (D)
        foreach ($postingsData as $docId => $docData) {
            $similarity = 0;
            $docMagnitudeSq = 0;
            
            foreach ($docData['matches'] as $term => $match) {
                $termId = $match['term_id'];
                
                // Cálculo de tf-idf para el documento (D)
                $tf = $match['term_frequency'] / $docData['total_terms'];
                $idf = $match['doc_count'] > 0 ? log($totalDocs / $match['doc_count']) : 0;
                $docWeight = $tf * $idf;
                
                // Suma para Similitud (numerador)
                if (isset($queryVector[$termId])) {
                    $similarity += $docWeight * $queryVector[$termId];
                }
                
                // Suma para la Magnitud del Documento (denominador)
                $docMagnitudeSq += pow($docWeight, 2);
            }
            
            $docMagnitude = sqrt($docMagnitudeSq);
            
            // Similitud Coseno: A · B / (|A| * |B|)
            if ($docMagnitude > 0 && $queryMagnitude > 0) {
                $cosineSimilarity = $similarity / ($docMagnitude * $queryMagnitude);
                
                // Verificar CADENAS si existen - CORREGIDO
                $validForAllPhrases = true;
                foreach ($phrases as $phraseData) {
                    if (!$parser->verifyPhrase($phraseData['terms'], $docData['matches'])) {
                        $validForAllPhrases = false;
                        break;
                    }
                }
                
                if ($validForAllPhrases) {
                    $docScores[$docId] = [
                        'score' => $cosineSimilarity,
                        'data' => $docData
                    ];
                }
            }
        }
        
        // 3. Ordenar y preparar resultados
        uasort($docScores, function($a, $b) {
            return $b['score'] <=> $a['score']; // Orden descendente por score
        });
        
        foreach ($docScores as $scoreData) {
            $resultadosIR[] = [
                'file_name' => $scoreData['data']['file_name'],
                'file_path' => $scoreData['data']['file_path'],
                'snippet' => $scoreData['data']['snippet'],
                'similitud_coseno' => $scoreData['score']
            ];
        }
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
                    <th>Fragmento de Texto (50 chars)</th>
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
        
        <!-- Sección de debug (opcional) -->
        <?php if (isset($_GET['debug']) && $_GET['debug'] == '1'): ?>
        <div style="margin-top: 30px; padding: 15px; background: #2d2d2d; border-radius: 8px;">
            <h3>Debug Info:</h3>
            <p><strong>Consulta:</strong> <?= htmlspecialchars($queryInput) ?></p>
            <p><strong>Términos extraídos:</strong> 
                <?php 
                if (isset($queryTerms)) {
                    echo implode(', ', $queryTerms);
                }
                ?>
            </p>
            <p><strong>Frases CADENA:</strong> 
                <?php 
                if (isset($phrases)) {
                    foreach ($phrases as $phrase) {
                        echo "'" . $phrase['original'] . "' → [" . implode(', ', $phrase['terms']) . "]<br>";
                    }
                }
                ?>
            </p>
            <p><strong>Total documentos encontrados:</strong> <?= count($resultadosIR) ?></p>
        </div>
        <?php endif; ?>
    </div>
</body>
</html>