// =========================================================
//  Lógica de Búsqueda (IR) y Relevancia
// =========================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['query']) && !empty($_POST['query'])) {
    $queryInput = $_POST['query'];

    // 1. Parsear y obtener términos de la consulta 
    $queryTerms = $parser->getIRTerms($queryInput); // Asumimos que esta función devuelve los términos limpios

    if ($totalDocs > 0 && !empty($queryTerms)) {

        // Convertir términos a una lista de cadenas para la subconsulta SQL 
        $termList = array_map(function($t) use ($conn) {
            return "'" . $conn->real_escape_string($t) . "'";
        }, $queryTerms);
        $termStr = implode(',', $termList); // <== FALTABA ESTO

        // SQL: Obtener toda la información necesaria para tf-idf y posiciones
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

                if (!isset($postingsData[$docId])) {
                    $postingsData[$docId] = [
                        'file_name' => $row['file_name'],
                        'file_path' => $row['file_path'],
                        'total_terms' => $row['total_terms'],
                        'matches' => [],
                        'snippet' => $row['snippet'],
                        'positions' => []
                    ];
                }
                $postingsData[$docId]['matches'][$term] = $row;
            }
        }

        // 2. Cálculos de Similitud Coseno (tf-idf)
        $docScores = [];
        $queryVector = [];
        $docMagnitudeCache = [];

        // a) Calcular pesos y magnitud de la consulta (Q)
        $resDict = $conn->query("SELECT term_id, doc_count, term_index FROM dictionary 
                                 WHERE term_index IN ($termStr)");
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
                $docScores[$docId] = [
                    'score' => $similarity / ($docMagnitude * $queryMagnitude),
                    'data' => $docData
                ];
            }
        }

        // 3. Ordenar y preparar resultados
        uasort($docScores, function($a, $b) {
            return $b['score'] <=> $a['score'];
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
