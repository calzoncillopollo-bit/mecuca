<?php
/**
 * M3U8 Stream Extractor - Versión Mejorada
 * Extrae enlaces M3U8 con tokens dinámicos de sitios de streaming
 * 
 * Uso: extractor.php?channel=amazon1
 * 
 * @version 2.0
 * @author Assistant
 */

header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    exit(0);
}

// Incluir JavaScriptUnpacker
require_once 'JavaScriptUnpacker.php';

/**
 * Clase principal para extracción de M3U8
 */
class M3U8Extractor {
    
    private $baseUrl = 'https://streamvv22.lat/global1.php';
    private $userAgent = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36';
    private $timeout = 30;
    private $debug = [];
    
    /**
     * Extrae M3U8 desde un canal específico
     */
    public function extractFromChannel($channel) {
        try {
            $url = $this->baseUrl . '?channel=' . urlencode($channel);
            $this->debug['target_url'] = $url;
            
            // Descargar contenido
            $content = $this->fetchContent($url);
            
            if (!$content) {
                throw new Exception('No se pudo obtener el contenido de la página');
            }
            
            $this->debug['content_length'] = strlen($content);
            
            // Estrategia 1: Buscar M3U8 directo en el contenido
            $m3u8 = $this->findM3U8Direct($content);
            if ($m3u8) {
                return [
                    'success' => true,
                    'url' => $m3u8,
                    'method' => 'direct',
                    'debug' => $this->debug
                ];
            }
            
            // Estrategia 2: Buscar en iframes embebidos
            $m3u8 = $this->findM3U8InIframes($content);
            if ($m3u8) {
                return [
                    'success' => true,
                    'url' => $m3u8,
                    'method' => 'iframe',
                    'debug' => $this->debug
                ];
            }
            
            // Estrategia 3: Desempaquetar JavaScript ofuscado
            $m3u8 = $this->findM3U8InPackedJS($content);
            if ($m3u8) {
                return [
                    'success' => true,
                    'url' => $m3u8,
                    'method' => 'unpacked_js',
                    'debug' => $this->debug
                ];
            }
            
            // Estrategia 4: Buscar en variables JavaScript
            $m3u8 = $this->findM3U8InJSVariables($content);
            if ($m3u8) {
                return [
                    'success' => true,
                    'url' => $m3u8,
                    'method' => 'js_variables',
                    'debug' => $this->debug
                ];
            }
            
            // Estrategia 5: Buscar en JSON embebido
            $m3u8 = $this->findM3U8InJSON($content);
            if ($m3u8) {
                return [
                    'success' => true,
                    'url' => $m3u8,
                    'method' => 'json',
                    'debug' => $this->debug
                ];
            }
            
            throw new Exception('No se encontró ningún enlace M3U8');
            
        } catch (Exception $e) {
            return [
                'success' => false,
                'error' => $e->getMessage(),
                'debug' => $this->debug
            ];
        }
    }
    
    /**
     * Descarga contenido con cURL
     */
    private function fetchContent($url, $referer = null) {
        $ch = curl_init();
        
        curl_setopt_array($ch, [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_USERAGENT => $this->userAgent,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => false,
            CURLOPT_ENCODING => '',
            CURLOPT_HTTPHEADER => [
                'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,image/webp,*/*;q=0.8',
                'Accept-Language: es-ES,es;q=0.9,en;q=0.8',
                'Accept-Encoding: gzip, deflate, br',
                'Connection: keep-alive',
                'Upgrade-Insecure-Requests: 1',
                'Sec-Fetch-Dest: document',
                'Sec-Fetch-Mode: navigate',
                'Sec-Fetch-Site: none',
                'Cache-Control: max-age=0'
            ]
        ]);
        
        if ($referer) {
            curl_setopt($ch, CURLOPT_REFERER, $referer);
        }
        
        $content = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        
        curl_close($ch);
        
        if ($httpCode !== 200) {
            $this->debug['http_code'] = $httpCode;
            return false;
        }
        
        return $content;
    }
    
    /**
     * Busca M3U8 directamente en el contenido
     */
    private function findM3U8Direct($content) {
        $patterns = [
            // index.m3u8 con token
            '/https?:\/\/[^\s\"\'\<\>]+\/index\.m3u8\?token=[^\s\"\'\<\>]+/i',
            // Cualquier M3U8 con token
            '/https?:\/\/[^\s\"\'\<\>]+\.m3u8\?token=[^\s\"\'\<\>]+/i',
            // M3U8 genérico
            '/https?:\/\/[^\s\"\'\<\>]+\.m3u8[^\s\"\'\<\>]*/i',
            // En comillas
            '/["\']([^"\']*index\.m3u8\?token=[^"\']+)["\']/i',
            '/["\']([^"\']*\.m3u8\?token=[^"\']+)["\']/i',
        ];
        
        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $content, $matches)) {
                $url = isset($matches[1]) ? $matches[1] : $matches[0];
                $url = html_entity_decode($url);
                
                if ($this->validateM3U8Url($url)) {
                    $this->debug['direct_pattern'] = $pattern;
                    return $url;
                }
            }
        }
        
        return null;
    }
    
    /**
     * Busca M3U8 en iframes embebidos
     */
    private function findM3U8InIframes($content) {
        // Buscar todos los iframes
        preg_match_all('/<iframe[^>]+src=["\']([^"\']+)["\'][^>]*>/i', $content, $matches);
        
        if (empty($matches[1])) {
            return null;
        }
        
        $this->debug['iframes_found'] = count($matches[1]);
        
        foreach ($matches[1] as $iframeUrl) {
            // Convertir URL relativa a absoluta
            $iframeUrl = $this->makeAbsoluteUrl($iframeUrl, $this->baseUrl);
            
            $this->debug['checking_iframe'] = $iframeUrl;
            
            // Descargar contenido del iframe
            $iframeContent = $this->fetchContent($iframeUrl, $this->baseUrl);
            
            if ($iframeContent) {
                // Buscar M3U8 en el contenido del iframe
                $m3u8 = $this->findM3U8Direct($iframeContent);
                if ($m3u8) {
                    $this->debug['iframe_source'] = $iframeUrl;
                    return $m3u8;
                }
                
                // Intentar desempaquetar JS en el iframe
                $m3u8 = $this->findM3U8InPackedJS($iframeContent);
                if ($m3u8) {
                    $this->debug['iframe_source'] = $iframeUrl;
                    return $m3u8;
                }
            }
        }
        
        return null;
    }
    
    /**
     * Desempaqueta JavaScript ofuscado y busca M3U8
     */
    private function findM3U8InPackedJS($content) {
        $unpacker = new JavaScriptUnpacker();
        
        // Buscar código empaquetado
        if (!$unpacker->Detect($content)) {
            return null;
        }
        
        try {
            $unpackedJS = $unpacker->Unpack($content);
            $this->debug['js_unpacked'] = true;
            $this->debug['unpacked_length'] = strlen($unpackedJS);
            
            // Buscar M3U8 en el código desempaquetado
            return $this->findM3U8Direct($unpackedJS);
            
        } catch (Exception $e) {
            $this->debug['unpack_error'] = $e->getMessage();
            return null;
        }
    }
    
    /**
     * Busca M3U8 en variables JavaScript
     */
    private function findM3U8InJSVariables($content) {
        $patterns = [
            // var source = "url"
            '/var\s+source\s*=\s*["\']([^"\']*\.m3u8[^"\']*)["\']/',
            '/var\s+src\s*=\s*["\']([^"\']*\.m3u8[^"\']*)["\']/',
            '/var\s+url\s*=\s*["\']([^"\']*\.m3u8[^"\']*)["\']/',
            '/var\s+stream\s*=\s*["\']([^"\']*\.m3u8[^"\']*)["\']/',
            // const/let
            '/(?:const|let)\s+(?:source|src|url|stream)\s*=\s*["\']([^"\']*\.m3u8[^"\']*)["\']/',
            // Objetos
            '/source\s*:\s*["\']([^"\']*\.m3u8[^"\']*)["\']/',
            '/src\s*:\s*["\']([^"\']*\.m3u8[^"\']*)["\']/',
            '/file\s*:\s*["\']([^"\']*\.m3u8[^"\']*)["\']/',
            '/hls\s*:\s*["\']([^"\']*\.m3u8[^"\']*)["\']/',
        ];
        
        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $content, $matches)) {
                $url = $matches[1];
                $url = html_entity_decode($url);
                
                if ($this->validateM3U8Url($url)) {
                    $this->debug['js_variable_pattern'] = $pattern;
                    return $url;
                }
            }
        }
        
        return null;
    }
    
    /**
     * Busca M3U8 en JSON embebido
     */
    private function findM3U8InJSON($content) {
        // Buscar bloques JSON
        preg_match_all('/\{[^{}]*\.m3u8[^{}]*\}/s', $content, $matches);
        
        foreach ($matches[0] as $jsonBlock) {
            try {
                $data = json_decode($jsonBlock, true);
                
                if (is_array($data)) {
                    $m3u8 = $this->searchM3U8InArray($data);
                    if ($m3u8) {
                        $this->debug['json_found'] = true;
                        return $m3u8;
                    }
                }
            } catch (Exception $e) {
                continue;
            }
        }
        
        return null;
    }
    
    /**
     * Busca M3U8 recursivamente en arrays
     */
    private function searchM3U8InArray($array) {
        foreach ($array as $value) {
            if (is_string($value) && strpos($value, '.m3u8') !== false) {
                if ($this->validateM3U8Url($value)) {
                    return $value;
                }
            } elseif (is_array($value)) {
                $result = $this->searchM3U8InArray($value);
                if ($result) {
                    return $result;
                }
            }
        }
        
        return null;
    }
    
    /**
     * Valida si una URL M3U8 es válida
     */
    private function validateM3U8Url($url) {
        // Limpiar URL
        $url = trim($url);
        $url = str_replace(['\\/', '\\'], ['/', ''], $url);
        
        // Debe contener .m3u8
        if (strpos($url, '.m3u8') === false) {
            return false;
        }
        
        // Debe ser una URL válida
        if (!filter_var($url, FILTER_VALIDATE_URL)) {
            return false;
        }
        
        // Debe usar http o https
        if (!preg_match('/^https?:\/\//i', $url)) {
            return false;
        }
        
        return true;
    }
    
    /**
     * Convierte URL relativa a absoluta
     */
    private function makeAbsoluteUrl($url, $base) {
        // Ya es absoluta
        if (preg_match('/^https?:\/\//i', $url)) {
            return $url;
        }
        
        $baseParts = parse_url($base);
        $baseScheme = $baseParts['scheme'] ?? 'https';
        $baseHost = $baseParts['host'] ?? '';
        $basePath = $baseParts['path'] ?? '';
        
        // URL relativa al dominio
        if (strpos($url, '/') === 0) {
            return $baseScheme . '://' . $baseHost . $url;
        }
        
        // URL relativa al directorio
        $baseDir = dirname($basePath);
        return $baseScheme . '://' . $baseHost . $baseDir . '/' . $url;
    }
}

// ============================================================================
// MANEJO DE LA PETICIÓN
// ============================================================================

$response = ['success' => false, 'url' => null, 'error' => null];

try {
    // Verificar parámetro channel
    if (!isset($_GET['channel'])) {
        throw new Exception('Parámetro "channel" requerido. Ejemplo: ?channel=amazon1');
    }
    
    $channel = $_GET['channel'];
    
    // Crear extractor
    $extractor = new M3U8Extractor();
    
    // Extraer M3U8
    $response = $extractor->extractFromChannel($channel);
    
} catch (Exception $e) {
    $response = [
        'success' => false,
        'error' => $e->getMessage()
    ];
}

// Retornar respuesta
echo json_encode($response, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
?>