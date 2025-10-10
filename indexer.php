<?php
// indexer.php

function normalize($text) {
    $text = mb_strtolower($text, 'UTF-8');
    $text = preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $text);
    $text = preg_replace('/\s+/', ' ', $text);
    return trim($text);
}

function indexFile($conn, $filePath, $fileName) {
    if (!$conn) throw new Exception("No hay conexión a la base de datos.");

    $uploadDir = 'uploaded_files/';
    if (!is_dir($uploadDir)) mkdir($uploadDir, 0777, true);

    $fileNameSafe = basename($fileName);
    $destination  = $uploadDir . $fileNameSafe;

    if (file_exists($destination)) {
        throw new Exception("El archivo '$fileNameSafe' ya ha sido indexado.");
    }
    if (!move_uploaded_file($filePath, $destination)) {
        throw new Exception("Error al mover el archivo.");
    }

    $fileContent       = file_get_contents($destination);
    $normalizedContent = normalize($fileContent);
    $terms             = array_filter(explode(' ', $normalizedContent));
    if (empty($terms)) throw new Exception("El archivo está vacío.");

    $totalTerms = count($terms);
    $stmt = $conn->prepare("INSERT INTO documents (file_name, file_path, total_terms) VALUES (?, ?, ?)");
    $stmt->bind_param("ssi", $fileNameSafe, $destination, $totalTerms);
    $stmt->execute();
    $docId = $conn->insert_id;
    $stmt->close();

    $termPositions = [];
    $termFrequency = [];
    $pos = 1;
    foreach ($terms as $term) {
        $termPositions[$term][] = $pos;
        $termFrequency[$term] = ($termFrequency[$term] ?? 0) + 1;
        $pos++;
    }

    foreach ($termPositions as $term => $positions) {
        $conn->begin_transaction();
        $stmt = $conn->prepare("SELECT term_id FROM dictionary WHERE term_index=? FOR UPDATE");
        $stmt->bind_param("s", $term);
        $stmt->execute();
        $res = $stmt->get_result();
        $row = $res->fetch_assoc();
        $stmt->close();

        if ($row) {
            $termId = $row['term_id'];
        } else {
            $stmt = $conn->prepare("INSERT INTO dictionary (term_index, doc_count, total_frequency) VALUES (?,0,0)");
            $stmt->bind_param("s", $term);
            $stmt->execute();
            $termId = $conn->insert_id;
            $stmt->close();
        }

        $snippet = "...";
        $charPos = mb_strpos(mb_strtolower($fileContent,'UTF-8'), $term);
        if ($charPos !== false) {
            $snippet = trim(mb_substr($fileContent, max(0,$charPos-25), 50, 'UTF-8')) . " ...";
        }

        $positionsJson = json_encode($positions);
        $tf = $termFrequency[$term];
        $stmt = $conn->prepare("INSERT INTO postings (term_id, doc_id, term_frequency, snippet, positions) VALUES (?,?,?,?,?)");
        $stmt->bind_param("iisis", $termId, $docId, $tf, $snippet, $positionsJson);
        $stmt->execute();
        $stmt->close();

        $stmt = $conn->prepare("UPDATE dictionary SET doc_count=doc_count+1, total_frequency=total_frequency+? WHERE term_id=?");
        $stmt->bind_param("ii", $tf, $termId);
        $stmt->execute();
        $stmt->close();

        $conn->commit();
    }
}