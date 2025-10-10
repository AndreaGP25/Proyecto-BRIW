<?php 
// QueryParser.php (Adaptado para Módulo IR) 
// Su función principal es extraer los términos relevantes para buscar en el índice. 
 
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
        if (preg_match('/CAMPOS\((.*?)\)$/i', $query, $matches)) { 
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
                    // CADENA: Conserva la frase intacta para la verificación de posición posterior 
                    $terms[] = $content; 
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
     
    // El método parse() anterior se omite ya que el IR usa getIRTerms(), 
    // pero si deseas mantener la funcionalidad de la búsqueda en Northwind, 
    // puedes usar el código anterior para el método parse(). 
 
} 
?> 