<?php
// QueryParser.php - VERSIÓN MEJORADA
require_once 'indexer.php';

class QueryParser {
    private $conn;
    
    public function __construct($conn) {
        $this->conn = $conn;
    }
    
    /**
     * Extrae los términos clave de la consulta del usuario
     */
    public function getIRTerms($user_query) {
        $terms = [];
        $query = $user_query;
        
        // 1. Eliminar CAMPOS() si existe
        if (preg_match("/CAMPOS\((.*?)\)$/i", $query, $matches)) {
            $query = str_ireplace($matches[0], '', $query);
        }
        
        // 2. Tokenización y Normalización
        $query = preg_replace('/\s+(AND|OR|NOT)\s+/i', ' ', $query);
        $query_parts = explode(' ', $query);
        
        foreach ($query_parts as $part) {
            $part = trim($part);
            if (empty($part)) continue;
            
            // Manejo de NOT
            if (strcasecmp($part, 'NOT') == 0) continue;
            if (preg_match('/^NOT\s+(.*)/i', $part, $matches)) {
                $part = trim($matches[1]);
            }
            
            // Manejo de funciones
            if (preg_match('/^(CADENA|PATRON)\s*\((.*?)\)$/i', $part, $matches)) {
                $funcType = $matches[1];
                $content = trim($matches[2]);
                
                if (strcasecmp($funcType, 'CADENA') == 0) {
                    // Para CADENA, agregar términos individuales para búsqueda
                    $normalizedPhrase = normalize($content);
                    $phraseTerms = explode(' ', $normalizedPhrase);
                    $terms = array_merge($terms, $phraseTerms);
                } else {
                    // PATRON: dividir en términos
                    $normContent = normalize($content);
                    $patternTerms = explode(' ', $normContent);
                    $terms = array_merge($terms, $patternTerms);
                }
            } else {
                // Palabra clave simple
                $normPart = normalize($part);
                if (!empty($normPart)) {
                    $terms[] = $normPart;
                }
            }
        }
        
        return array_values(array_filter(array_unique($terms)));
    }
    
    /**
     * Extrae frases CADENA específicas
     */
    public function extractPhrases($user_query) {
        $phrases = [];
        
        if (preg_match_all('/CADENA\s*\((.*?)\)/i', $user_query, $matches)) {
            foreach ($matches[1] as $phrase) {
                $phrase = trim($phrase);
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
     * Verifica si una CADENA aparece en un documento - OPTIMIZADO
     */
    public function verifyPhrase($phraseTerms, $docMatches) {
        if (count($phraseTerms) < 1) return true;
        
        // Para una sola palabra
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
        
        // Convertir arrays de posiciones a sets para búsqueda O(1)
        $positionSets = [];
        foreach ($phraseTerms as $i => $term) {
            if ($i === 0) continue; // Ya tenemos el primero
            $positions = json_decode($docMatches[$term]['positions'], true);
            $positionSets[$term] = array_flip($positions);
        }
        
        // Verificar posiciones consecutivas
        foreach ($firstPositions as $startPos) {
            $allTermsMatch = true;
            
            for ($i = 1; $i < count($phraseTerms); $i++) {
                $currentTerm = $phraseTerms[$i];
                $expectedPos = $startPos + $i;
                
                if (!isset($positionSets[$currentTerm][$expectedPos])) {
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