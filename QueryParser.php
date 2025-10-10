<?php
// QueryParser.php (COMPLETO Y CORREGIDO)

require_once 'indexer.php'; // Para usar la función normalize

class QueryParser {
    private $conn;
    
    public function __construct($conn) {
        $this->conn = $conn;
    }
    
    /**
     * Extrae los términos clave de la consulta del usuario, normalizados para IR.
     * Ignora operadores (AND, OR, NOT) y CAMPOS() para el propósito del tf-idf,
     * pero identifica CADENA() y PATRON().
     *
     * @param string $user_query La consulta completa del usuario.
     * @return array Una lista de términos únicos y normalizados.
     */
    public function getIRTerms($user_query) {
        $terms = [];
        $query = $user_query;
        
        // 1. Eliminar CAMPOS() si existe (no es relevante para la extracción de términos)
        if (preg_match("/CAMPOS\((.*?)\)$/i", $query, $matches)) {
            $query = str_ireplace($matches[0], '', $query);
        }
        
        // 2. Tokenización y Normalización (simplificada para extracción de términos)
        // Reemplaza operadores lógicos por espacios para que solo queden términos
        $query = preg_replace('/\s+(AND|OR|NOT)\s+/i', ' ', $query);
        $query_parts = explode(' ', $query);
        
        foreach ($query_parts as $part) {
            $part = trim($part);
            if (empty($part)) continue;
            
            // Manejo de NOT (lo ignora, solo queremos el término a buscar)
            if (strcasecmp($part, 'NOT') == 0) continue;
            if (preg_match('/^NOT\s+(.*)/i', $part, $matches)) {
                $part = trim($matches[1]);
            }
            
            // Manejo de funciones: extrae el contenido y lo normaliza
            if (preg_match('/^(CADENA|PATRON)\s*\((.*?)\)$/i', $part, $matches)) {
                $funcType = $matches[1];
                $content = trim($matches[2]);
                
                if (strcasecmp($funcType, 'CADENA') == 0) {
                    // CADENA: Normalizar la frase completa y agregar como término individual
                    $normalizedPhrase = normalize($content);
                    if (!empty($normalizedPhrase)) {
                        $terms[] = $normalizedPhrase;
                    }
                } else {
                    // PATRON: Lo normaliza y lo divide en términos
                    $normContent = normalize($content);
                    $patternTerms = explode(' ', $normContent);
                    $terms = array_merge($terms, $patternTerms);
                }
            } else {
                // Palabra clave simple: normaliza y agrega
                $normPart = normalize($part);
                if (!empty($normPart)) {
                    $terms[] = $normPart;
                }
            }
        }
        
        // Retorna solo términos únicos y no vacíos
        return array_values(array_filter(array_unique($terms)));
    }
    
    /**
     * Extrae frases CADENA específicas de la consulta para verificación de posiciones
     */
    public function extractPhrases($user_query) {
        $phrases = [];
        
        if (preg_match_all('/CADENA\s*\((.*?)\)/i', $user_query, $matches)) {
            foreach ($matches[1] as $phrase) {
                $phrase = trim($phrase);
                // Normalizar la frase para búsqueda
                $normalizedPhrase = normalize($phrase);
                $phraseTerms = explode(' ', $normalizedPhrase);
                $phrases[] = [
                    'original' => $phrase,
                    'normalized' => $normalizedPhrase,
                    'terms' => $phraseTerms
                ];
            }
        }
        
        return $phrases;
    }
    
    /**
     * Verifica si una CADENA (frase exacta) aparece en un documento
     * @param array $phraseTerms Términos de la frase normalizados
     * @param array $docMatches Datos de coincidencias del documento
     * @return bool True si la frase aparece exactamente
     */
    public function verifyPhrase($phraseTerms, $docMatches) {
        if (count($phraseTerms) < 1) return true;
        
        // Para una sola palabra, solo verificar que existe
        if (count($phraseTerms) == 1) {
            return isset($docMatches[$phraseTerms[0]]);
        }
        
        // Verificar que todos los términos estén en el documento
        foreach ($phraseTerms as $term) {
            if (!isset($docMatches[$term])) {
                return false;
            }
        }
        
        // Obtener posiciones del primer término
        $firstTerm = $phraseTerms[0];
        $firstPositions = json_decode($docMatches[$firstTerm]['positions'], true);
        
        if (empty($firstPositions)) return false;
        
        // Para cada posición del primer término, verificar que los siguientes
        // términos aparezcan en posiciones consecutivas
        foreach ($firstPositions as $startPos) {
            $allTermsMatch = true;
            
            for ($i = 1; $i < count($phraseTerms); $i++) {
                $currentTerm = $phraseTerms[$i];
                $expectedPos = $startPos + $i;
                $currentPositions = json_decode($docMatches[$currentTerm]['positions'], true);
                
                if (!in_array($expectedPos, $currentPositions)) {
                    $allTermsMatch = false;
                    break;
                }
            }
            
            if ($allTermsMatch) {
                return true;
            }
        }
        
        return false;
    }
}
?>