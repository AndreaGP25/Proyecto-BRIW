<?php
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/QueryParser.php';
require_once 'indexer.php';

// Variables de control y estado
$ir_message = '';
$ir_error = '';
$resultadosIR = [];
$totalDocs = 0;
$queryInput = '';
$debugEnabled = isset($_GET['debug']) && $_GET['debug'] == '1';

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

// ----
// Lógica de Indicación (Carga de Archivos)
// ----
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
// Lógica de Búsqueda (IR) y Relevancia
// ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['query']) && !empty($_POST['query'])) {
    $queryInput = $_POST['query'];
    $queryTerms = $parser->getIRTerms($queryInput);
    
    // Extraer CADENAS para verificación posterior
    $phrases = $parser->extractPhrases($queryInput);
    
    if ($totalDocs > 0 && !empty($queryTerms)) {
        // Separar términos normales de patrones y cadenas
        $normalTerms = [];
        $patronTerms = [];
        $cadenaTerms = [];
        
        foreach ($queryTerms as $term) {
            if (strpos($term, 'PATRON:') === 0) {
                $patronTerms[] = $term;
            } elseif (strpos($term, 'CADENA:') === 0) {
                $cadenaTerms[] = substr($term, 7); // Remover el prefijo CADENA:
            } else {
                $normalTerms[] = $term;
            }
        }

        // Para patrones, buscamos palabras que contengan el patrón
        if (!empty($patronTerms) && empty($normalTerms) && empty($cadenaTerms)) {
            $patronConditions = [];
            foreach ($patronTerms as $patronTerm) {
                $patron = substr($patronTerm, 7); // Remover 'PATRON:'
                // Normalizar el patrón igual que en el indexador (quita puntuación y normaliza espacios)
                if (function_exists('normalize')) {
                    $patron = normalize($patron);
                } else {
                    $patron = mb_strtolower($patron, 'UTF-8');
                    $patron = preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $patron);
                    $patron = preg_replace('/\s+/', ' ', $patron);
                    $patron = trim($patron);
                }
                $patron = $conn->real_escape_string($patron);
                // Usar collation insensible a mayúsc/minúsc y acentos si está disponible
                // la base de datos aquí usa utf8mb4, así que usamos utf8mb4_general_ci
                $patronConditions[] = "dict.term_index LIKE '%$patron%' COLLATE utf8mb4_general_ci";
            }
            $patronWhere = '(' . implode(' OR ', $patronConditions) . ')';

            $sql = "SELECT p.doc_id, p.term_id, p.term_frequency, p.snippet, p.positions,
                           d.file_name, d.file_path, d.total_terms, d.normalized_text,
                           dict.doc_count, dict.term_index
                    FROM dictionary dict
                    JOIN postings p ON dict.term_id = p.term_id
                    JOIN documents d ON p.doc_id = d.doc_id
                    WHERE $patronWhere";
        } else {
            // Convertir términos normales y cadenas a una lista para la subconsulta SQL
            // Además agregar los términos individuales de las frases CADENA para traer sus postings
            $searchTerms = array_merge($normalTerms, $cadenaTerms);
            if (!empty($phrases)) {
                foreach ($phrases as $ph) {
                    if (isset($ph['terms']) && is_array($ph['terms'])) {
                        foreach ($ph['terms'] as $pt) {
                            $searchTerms[] = $pt;
                        }
                    }
                }
            }

            // Si hay PATRON(...) en la consulta mezclada, expandir los patrones a términos del diccionario
            if (!empty($patronTerms)) {
                foreach ($patronTerms as $patronTerm) {
                    $patronRaw = substr($patronTerm, 7);
                    if (function_exists('normalize')) $patronRaw = normalize($patronRaw);
                    $patronEsc = $conn->real_escape_string($patronRaw);
                    $dq = "SELECT term_index FROM dictionary WHERE term_index LIKE '%$patronEsc%' COLLATE utf8mb4_general_ci";
                    $rpat = $conn->query($dq);
                    if ($rpat && $rpat->num_rows > 0) {
                        while ($dr = $rpat->fetch_assoc()) {
                            $searchTerms[] = $dr['term_index'];
                        }
                    }
                }
            }

            // Normalizar y eliminar duplicados
            $searchTerms = array_values(array_unique(array_filter($searchTerms)));
            $termList = array_map(function($t) use ($conn) { 
                return "'" . $conn->real_escape_string($t) . "'"; 
            }, $searchTerms);
            $termStr = implode(',', $termList);
            
            // SQL: Obtiene toda la información necesaria para el cálculo de tf-idf y las posiciones
            $sql = "SELECT p.doc_id, p.term_id, p.term_frequency, p.snippet, p.positions,
                           d.file_name, d.file_path, d.total_terms, d.normalized_text, dict.doc_count, dict.term_index
                    FROM postings p
                    JOIN documents d ON p.doc_id = d.doc_id
                    JOIN dictionary dict ON p.term_id = dict.term_id
                    WHERE dict.term_index IN ($termStr)";
        }
        
        $resIR = $conn->query($sql);

        // Leer todos los resultados en memoria (para poder reutilizarlos)
        $rows = [];
        if ($resIR) {
            while ($r = $resIR->fetch_assoc()) {
                $rows[] = $r;
            }
        }

        // Construir $postingsData a partir de las filas leídas (necesario antes de cualquier debug/impresión)
        $postingsData = [];
        foreach ($rows as $row) {
            $docId = $row['doc_id'];
            if (!isset($postingsData[$docId])) {
                $postingsData[$docId] = [
                    'file_name' => $row['file_name'],
                    'file_path' => $row['file_path'],
                    'total_terms' => $row['total_terms'],
                    'matches' => [],
                    'snippet' => $row['snippet'] ?: '...',
                    'normalized_text' => $row['normalized_text']
                ];
            }
            if ($row['term_index'] !== null) {
                $postingsData[$docId]['matches'][$row['term_index']] = $row;
            }
        }

        // Si es búsqueda de sólo patrones, listar términos del diccionario que coinciden
            if (!empty($patronTerms) && empty($normalTerms) && empty($cadenaTerms)) {
                foreach ($patronTerms as $patronTerm) {
                    $raw = substr($patronTerm, 7);
                    $norm = function_exists('normalize') ? normalize($raw) : mb_strtolower($raw, 'UTF-8');
                    $q = $conn->real_escape_string($norm);
                    $dq = "SELECT term_index FROM dictionary WHERE term_index LIKE '%$q%' COLLATE utf8mb4_general_ci LIMIT 50";
                    $r2 = $conn->query($dq);
                    if ($r2 === false) {
                        echo "Error al consultar dictionary: " . $conn->error . "\n";
                        continue;
                    }
                }

                // Añadir detalles de TF-IDF para cada documento
                foreach ($postingsData as $docId => $docData) {
                    $termVec = [];
                    foreach ($docData['matches'] as $t => $m) {
                        $tf = $m['term_frequency'] / max(1, $docData['total_terms']);
                        $df = max(1, $m['doc_count']);
                        $idf = log($totalDocs / $df);
                        $tfidf = $tf * $idf;
                        $termVec[$t] = $tfidf;
                        
                    
                    // Calcular similitud coseno
                    $dot = 0;
                    $normQ = 0;
                    $normD = 0;
                    foreach ($termVec as $t => $tfidf) {
                        $dot += $tfidf; // consulta tiene peso 1
                        $normD += $tfidf * $tfidf;
                    }
                    $normQ = count($termVec); // consulta tiene 1's
                    if ($normQ > 0 && $normD > 0) {
                        $cosine = $dot / (sqrt($normQ) * sqrt($normD));
                    }
                }
            }
        }

        // Las filas ya fueron leídas y $postingsData construido arriba (variable $rows)
        
    // 2. Cálculos de Similitud Coseno (tf-idf) y scoring por condición
        $docScores = [];
        $queryVector = [];

        // Separar términos normales de patrones y cadenas
        $normalTerms = [];
        $patronTerms = [];
        $cadenaTerms = [];
        foreach ($queryTerms as $term) {
            if (strpos($term, 'PATRON:') === 0) {
                $patronTerms[] = $term;
            } elseif (strpos($term, 'CADENA:') === 0) {
                $cadenaTerms[] = $term;
            } else {
                $normalTerms[] = $term;
            }
        }

        // Construir AST para manejo de operadores
        $ast = $parser->parse($queryInput);

        $leafRawDebug = [];
        $computeLeafScores = function($leaf) use (&$postingsData, $totalDocs, $conn, $parser, &$leafRawDebug, $debugEnabled) {
            $scores = [];
            $tipo = $leaf['Tipo'];
            $term = $leaf['Termino'];

            if ($tipo === 'WORD') {
                // Para cada documento, si el término está presente en matches, calcular tf*idf
                foreach ($postingsData as $docId => $docData) {
                    if (isset($docData['matches'][$term])) {
                        $m = $docData['matches'][$term];
                        $tf = ($m['term_frequency'] / max(1, $docData['total_terms']));
                        $df = max(1, $m['doc_count']);
                        $idf = $df > 0 ? log($totalDocs / $df) : 0;
                        $scores[$docId] = $tf * $idf;
                    }
                }
            } elseif ($tipo === 'PATRON') {
                // Usar similitud coseno para coincidencias de PATRON
                $pat = $term;
                if (strpos($pat, 'PATRON:') === 0) $pat = substr($pat, 7);

                // 1. Encontrar todos los términos que coinciden con el patrón
                $matchedTerms = [];
                foreach ($postingsData as $docData) {
                    foreach ($docData['matches'] as $t => $m) {
                        if (stripos($t, $pat) !== false) {
                            $matchedTerms[$t] = true;
                        }
                    }
                }
                $matchedTerms = array_keys($matchedTerms);
                
                if (!empty($matchedTerms)) {
                    // 2. Vector de consulta: all matched terms equally weighted
                    $queryVector = array_fill_keys($matchedTerms, 1.0);
                    
                    // 3. For each document compute cosine similarity
                    foreach ($postingsData as $docId => $docData) {
                        $docVector = [];
                        $dot = 0;
                        $normQ = count($matchedTerms);
                        $normD = 0;
                        
                        // Build document vector with tf-idf weights
                        foreach ($matchedTerms as $mt) {
                            if (isset($docData['matches'][$mt])) {
                                $m = $docData['matches'][$mt];
                                $tf = $m['term_frequency'] / max(1, $docData['total_terms']);
                                $df = max(1, $m['doc_count']);
                                $idf = $df > 0 ? log($totalDocs / $df) : 0;
                                $docVector[$mt] = $tf * $idf;
                                
                                $dot += $docVector[$mt]; // Q[i]=1 so just add D[i]
                                $normD += $docVector[$mt] * $docVector[$mt];
                            }
                        }
                        
                        // Compute cosine similarity if vectors non-zero
                        if ($normQ > 0 && $normD > 0) {
                            $scores[$docId] = $dot / (sqrt($normQ) * sqrt($normD));
                        }
                    }
                }
            } elseif ($tipo === 'CADENA') {
                $rawPhrase = $term;
                $phraseTerms = preg_split('/\s+/', mb_strtolower($rawPhrase, 'UTF-8'));
                $termIdfs = [];
                foreach ($phraseTerms as $pt) {
                    $df = 0;
                    foreach ($postingsData as $docId => $docData) {
                        if (isset($docData['matches'][$pt])) {
                            $df = max($df, intval($docData['matches'][$pt]['doc_count']));
                        }
                    }
                    $df = max(1, $df);
                    $termIdfs[] = ($df > 0 ? log($totalDocs / $df) : 0);
                }
                $avgIdf = count($termIdfs) ? array_sum($termIdfs) / count($termIdfs) : 0;

                foreach ($postingsData as $docId => $docData) {
                    $occ = $parser->countPhraseOccurrences($phraseTerms, $docData['matches']);
                    if ($occ > 0) {
                        $tf_phrase = $occ / max(1, $docData['total_terms']);
                        $scores[$docId] = $tf_phrase * $avgIdf;
                    }
                }
            }

            return $scores;
        };

        // recolectar relevancia de las hojas y normalizar caché
        $leafCache = [];

        // evaluar AST recursivamente
        $eval = function($node) use (&$eval, &$computeLeafScores, &$leafCache) {
            // hoja
            if (isset($node['Termino'])) {
                $key = $node['Tipo'] . ':' . $node['Termino'];
                if (!isset($leafCache[$key])) {
                    $raw = $computeLeafScores($node);
                    $max = 0;
                    foreach ($raw as $v) if ($v > $max) $max = $v;
                    $norm = [];
                    if ($max > 0) {
                        foreach ($raw as $doc => $v) $norm[$doc] = $v / $max;
                    }
                    $leafCache[$key] = $norm;
                }
                return $leafCache[$key];
            }

            // nodo de operadores
            $left = $eval($node['Izq']);
            $right = $eval($node['Der']);
            $res = [];
            $op = strtoupper($node['Op']);
            if ($op === 'OR') { // OR -> unión: sumar relevancias y normalizar
                $docs = array_unique(array_merge(array_keys($left), array_keys($right)));
                foreach ($docs as $d) {
                    $l = $left[$d] ?? 0;
                    $r = $right[$d] ?? 0;
                    $res[$d] = ($l + $r) / 2;
                } 
            } else { // AND -> interscción: multiplicar relevancias
                foreach ($left as $d => $lv) {
                    if (isset($right[$d])) {
                        $res[$d] = $lv * $right[$d];
                    }
                }
            }
            return $res;
        };

        $finalScores = $eval($ast['Consulta']);

        // Preparar resultadosIR from finalScores sorted desc
        arsort($finalScores);
        foreach ($finalScores as $docId => $score) {
            if (isset($postingsData[$docId])) {
                $d = $postingsData[$docId];
                $resultadosIR[] = [
                    'file_name' => $d['file_name'],
                    'file_path' => $d['file_path'],
                    'snippet' => $d['snippet'],
                    'similitud_coseno' => $score
                ];
            }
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
            <form action="index.php<?php if(isset($debugEnabled) && $debugEnabled) echo '?debug=1'; ?>" method="post" id="search-form">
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
        
    </div>
</body>
</html>