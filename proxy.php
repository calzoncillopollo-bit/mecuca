<?php
/**
 * Proxy CORS para M3U8 Streams - Versión Mejorada
 * Maneja peticiones con headers apropiados para evitar errores 403/CORS
 * Soporta streamvv22.lat y otros dominios de streaming
 * 
 * Uso: proxy.php?url=https://example.com/stream.m3u8
 * 
 * @version 2.0
 * @author Assistant
 */

// Configuración CORS
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With, Range');
header('Access-Control-Expose-Headers: Content-Length, Content-Range, Accept-Ranges');

// Manejo de solicitudes OPTIONS (CORS preflight)
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

class StreamProxy {
    
    private $userAgent = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36';
    private $timeout = 30;
    private $allowedDomains = [
        'streamvv22.lat',
        'fubohd.com',
        'tyg2mnl9.fubohd.com',
        'la14hd.com',
        'golazoplay.com'
    ];
    
    /**
     * Proxy una URL con headers apropiados
     */
    public function proxyUrl($url) {
        try {
            // Validar URL
            if (!filter_var($url, FILTER_VALIDATE_URL)) {
                throw new Exception('URL inválida');
            }
            
            // Verificar que sea una URL de stream válida
            if (!$this->isValidStreamUrl($url)) {
                throw new Exception('URL de stream no válida o dominio no permitido');
            }
            
            // Determinar referer dinámicamente
            $referer = $this->getRefererForUrl($url);
            
            // Obtener rango si se solicita
            $range = isset($_SERVER['HTTP_RANGE']) ? $_SERVER['HTTP_RANGE'] : null;
            
            // Usar cURL para mejor control de headers
            $ch = curl_init();
            
            $headers = [
                'Origin: ' . $this->getOriginForUrl($url),
                'Accept: */*',
                'Accept-Language: es-ES,es;q=0.9,en;q=0.8',
                'Accept-Encoding: gzip, deflate, br',
                'Connection: keep-alive',
                'Sec-Fetch-Dest: empty',
                'Sec-Fetch-Mode: cors',
                'Sec-Fetch-Site: cross-site'
            ];
            
            // Agregar Range header si existe
            if ($range) {
                $headers[] = 'Range: ' . $range;
            }
            
            curl_setopt_array($ch, [
                CURLOPT_URL => $url,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS => 5,
                CURLOPT_TIMEOUT => $this->timeout,
                CURLOPT_USERAGENT => $this->userAgent,
                CURLOPT_REFERER => $referer,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_SSL_VERIFYHOST => false,
                CURLOPT_ENCODING => '',
                CURLOPT_HEADERFUNCTION => [$this, 'handleResponseHeaders']
            ]);
            
            $response = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $contentType = curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
            
            if (curl_error($ch)) {
                throw new Exception('Error cURL: ' . curl_error($ch));
            }
            
            curl_close($ch);
            
            // Manejar códigos de respuesta
            if ($httpCode === 206) {
                // Partial Content - OK para streaming
                http_response_code(206);
            } elseif ($httpCode !== 200) {
                throw new Exception("HTTP $httpCode: Error al obtener el stream");
            }
            
            // Establecer headers de respuesta apropiados
            $this->setContentTypeHeader($url, $contentType);
            
            // Procesar contenido M3U8 si es necesario
            if ($this->isM3U8Url($url)) {
                $response = $this->processM3U8Content($response, $url);
            }
            
            return $response;
            
        } catch (Exception $e) {
            http_response_code(500);
            header('Content-Type: application/json');
            return json_encode([
                'error' => true,
                'message' => $e->getMessage()
            ]);
        }
    }
    
    /**
     * Manejar headers de respuesta
     */
    private function handleResponseHeaders($ch, $header) {
        $headerName = trim(explode(':', $header)[0]);
        
        // Reenviar ciertos headers importantes
        $allowedHeaders = [
            'Content-Length',
            'Content-Range',
            'Accept-Ranges',
            'Last-Modified',
            'ETag',
            'Cache-Control',
            'Expires'
        ];
        
        if (in_array($headerName, $allowedHeaders) && strpos($header, ':') !== false) {
            header(trim($header));
        }
        
        return strlen($header);
    }
    
    /**
     * Establecer Content-Type apropiado
     */
    private function setContentTypeHeader($url, $contentType) {
        if ($this->isM3U8Url($url)) {
            header('Content-Type: application/vnd.apple.mpegurl');
        } elseif (strpos($url, '.ts') !== false) {
            header('Content-Type: video/mp2t');
        } elseif (strpos($url, '.m4s') !== false) {
            header('Content-Type: video/iso.segment');
        } elseif ($contentType) {
            header('Content-Type: ' . $contentType);
        } else {
            header('Content-Type: application/octet-stream');
        }
    }
    
    /**
     * Procesar contenido M3U8 para URLs relativas
     */
    private function processM3U8Content($content, $baseUrl) {
        $lines = explode("\n", $content);
        $processedLines = [];
        $baseUrlParts = parse_url($baseUrl);
        $baseUrlPrefix = $baseUrlParts['scheme'] . '://' . $baseUrlParts['host'];
        
        if (isset($baseUrlParts['port'])) {
            $baseUrlPrefix .= ':' . $baseUrlParts['port'];
        }
        
        $basePath = dirname($baseUrlParts['path']);
        
        foreach ($lines as $line) {
            $line = trim($line);
            
            // Si la línea es una URL relativa, convertirla a absoluta
            if (!empty($line) && 
                !str_starts_with($line, '#') && 
                !str_starts_with($line, 'http://') && 
                !str_starts_with($line, 'https://')) {
                
                if (str_starts_with($line, '/')) {
                    // URL absoluta relativa al dominio
                    $line = $baseUrlPrefix . $line;
                } else {
                    // URL relativa al directorio actual
                    $line = $baseUrlPrefix . $basePath . '/' . $line;
                }
                
                // Proxy las URLs de segmentos también
                $proxyUrl = $_SERVER['REQUEST_SCHEME'] . '://' . $_SERVER['HTTP_HOST'] . 
                            $_SERVER['SCRIPT_NAME'] . '?url=' . urlencode($line);
                $line = $proxyUrl;
            }
            
            $processedLines[] = $line;
        }
        
        return implode("\n", $processedLines);
    }
    
    /**
     * Verificar si es URL M3U8
     */
    private function isM3U8Url($url) {
        return strpos($url, '.m3u8') !== false;
    }
    
    /**
     * Validar si es una URL de stream válida
     */
    private function isValidStreamUrl($url) {
        $parsedUrl = parse_url($url);
        $domain = $parsedUrl['host'] ?? '';
        
        // Verificar dominio permitido
        foreach ($this->allowedDomains as $allowedDomain) {
            if (strpos($domain, $allowedDomain) !== false) {
                return true;
            }
        }
        
        // Verificar extensión válida
        $allowedExtensions = ['.m3u8', '.ts', '.m4s', '.mp4'];
        foreach ($allowedExtensions as $ext) {
            if (strpos($url, $ext) !== false) {
                return true;
            }
        }
        
        return false;
    }
    
    /**
     * Obtener referer apropiado según la URL
     */
    private function getRefererForUrl($url) {
        $parsedUrl = parse_url($url);
        $domain = $parsedUrl['host'] ?? '';
        
        if (strpos($domain, 'streamvv22.lat') !== false) {
            return 'https://streamvv22.lat/';
        } elseif (strpos($domain, 'fubohd.com') !== false) {
            return 'https://fubohd.com/';
        } elseif (strpos($domain, 'la14hd.com') !== false) {
            return 'https://la14hd.com/';
        }
        
        return 'https://' . $domain . '/';
    }
    
    /**
     * Obtener origin apropiado según la URL
     */
    private function getOriginForUrl($url) {
        $parsedUrl = parse_url($url);
        $domain = $parsedUrl['host'] ?? '';
        $scheme = $parsedUrl['scheme'] ?? 'https';
        
        return $scheme . '://' . $domain;
    }
}

// ============================================================================
// MANEJO DE LA PETICIÓN
// ============================================================================

try {
    if (!isset($_GET['url'])) {
        throw new Exception('Parámetro URL requerido. Ejemplo: ?url=https://example.com/stream.m3u8');
    }
    
    $url = $_GET['url'];
    $proxy = new StreamProxy();
    
    echo $proxy->proxyUrl($url);
    
} catch (Exception $e) {
    http_response_code(400);
    header('Content-Type: application/json');
    echo json_encode([
        'error' => true,
        'message' => $e->getMessage()
    ]);
}
?>