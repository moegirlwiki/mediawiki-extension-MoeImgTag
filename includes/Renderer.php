<?php

namespace Moegirl\ImgTag;

use MediaWiki\Html\Html;
use MediaWiki\MediaWikiServices;
use MediaWiki\Status\Status;
use MediaWiki\Parser\Parser;
use MediaWiki\Parser\PPFrame;
use MediaWiki\Parser\Sanitizer;

class Renderer {
  const IMG_SELF_CLOSING_MARK = 'data-img-unsafe-self-closing';
  private const MAX_HOST_LENGTH = 253;
  private const MAX_RAW_HOST_LENGTH = 1024;
  private const MAX_PATTERN_CACHE_SIZE = 1024;
  private static array $loggedConfigErrors = [];
  private static array $parsedPatternCache = [];
  private static array $listConfigCache = [];

  public static function createImgElement(array $attribs = []) {
    $src = $attribs['src'] ?? '';

    // {{filepath:xxx|nowiki}} 可能会给出一个奇怪的 url，我们简单地处理一下
    if (strpos($src, '&#58;//') !== false) {
      // 替换 &#58; 为 :
      $src = str_replace('&#58;//', '://', $src);
    }
    // 如果开头是 //，我们补全协议
    if (strpos($src, '//') === 0) {
      $src = "https:$src";
    }

    if (empty($src)) {
      return ['', 'isHTML' => true];
    }

    $srcValidationStatus = self::validateSrc($src);
    if (!$srcValidationStatus->isGood()) {
      return [
        Html::rawElement(
          'span',
          [
            'class' => 'error moe-img-error',
            'data-src-input' => $src,
          ],
          $srcValidationStatus->getMessage()->text()
        ),
        'isError' => true,
        'isHTML' => true,
      ];
    }

    $attribs = array_merge($attribs, [
      'src' => $src,
      'style' => $attribs['style'] ?? '',
      'class' => $attribs['class'] ?? '',
    ]);
    $attribs = Sanitizer::validateTagAttributes($attribs, 'img');

    // 如果没有设置 loading 属性，则默认为 lazy
    if (isset($attribs['loading']) && $attribs['loading'] === 'eager') {
      $attribs['loading'] = 'eager';
    } else {
      $attribs['loading'] = 'lazy';
    }

    $html = Html::element('img', $attribs);

    return [
      $html,
      'isHTML' => true,
    ];
  }

  public static function renderImgTag($input, array $args, Parser $parser, PPFrame $ppframe) {
    $src = isset($args['src']) ? trim($args['src']) : '';
    $class = isset($args['class']) ? $args['class'] : '';

    // 在某些极其抽象的使用场景下，src 会出现在 $input 中
    // 比如用户错写成 <img>$input</img> 或者 {{ #tag:img | $input }}
    // 不论如何，我们还是处理一下
    if (empty($src) && !empty($input)) {
      $src = trim($input);
    }

    if (empty($src)) {
      return ''; // 如果 src 仍然为空，则不渲染 img 标签
    }

    $attribs = array_merge($args, [
      'src' => $src,
      'class' => $class ?? '',
    ]);

    // 添加额外属性方便维护
    $attribs['class'] .= ' moe-img-hook';

    return self::createImgElement($attribs);
  }

  public static function renderImgFunction(Parser $parser, ...$args): string|array {
    $options = self::extractParserFunctionOptions($args);
    $src = $options['src'] ?? $args[0] ?? '';
    if (empty($src)) {
      return '';
    }

    $attribs = array_merge($options, [
      'src' => $src,
      'class' => $options['class'] ?? '',
    ]);

    // 添加额外属性方便维护
    $attribs['class'] .= ' moe-img-function';

    switch ($parser->getOutputType()) {
      case Parser::OT_WIKI:
        return $attribs['src'];
      case Parser::OT_PLAIN:
        return [$attribs['src'], 'noparse' => true];
      default:
        return self::createImgElement($attribs);
    }
  }

  private static function extractParserFunctionOptions(array $options): array {
    $results = [];
    foreach ($options as $option) {
      $pair = array_map('trim', explode('=', $option, 2));
      if (count($pair) === 2) {
        $results[$pair[0]] = $pair[1];
      }
      if (count($pair) === 1) {
        $results[$pair[0]] = true;
      }
    }
    return $results;
  }

  /**
   * 校验 <img src> 初始 URL 是否安全且符合黑白名单规则。
   * 注意：本扩展仅控制渲染输出到浏览器的初始 src URL，不代理请求也不跟踪服务端重定向。
   */
  public static function validateSrc($src = '') {
    $src = trim((string)$src);
    $status = Status::newGood();

    if (empty($src)) {
      return $status->newFatal('imgtag-empty-src');
    }

    $conf = MediaWikiServices::getInstance()->getMainConfig();
    $errorKey = self::validateSrcAgainstLists(
      $src,
      $conf->get('MoeImgTagWhitelist'),
      $conf->get('MoeImgTagBlacklist'),
      $conf->get('MoeImgTagBlacklistExceptions')
    );

    return $errorKey === null ? $status : $status->newFatal($errorKey);
  }

  public static function validateSrcAgainstLists(
    string $src,
    mixed $whiteList,
    mixed $blackList = [],
    mixed $blackListExceptions = []
  ): ?string {
    $src = trim($src);
    if (empty($src)) {
      return 'imgtag-empty-src';
    }

    // 禁止危险协议与编码绕过
    $decodedSrc = urldecode($src);
    if (preg_match('/[\x00-\x1f\x7f]/', $decodedSrc) ||
        preg_match('/^\s*(data:|blob:|javascript:|vbscript:|file:|ftp:)/i', $src) ||
        preg_match('/^\s*(data:|blob:|javascript:|vbscript:|file:|ftp:)/i', $decodedSrc)) {
      return 'imgtag-invalid-src';
    }

    $parsedSrc = self::parseHttpUrl($src);
    if ($parsedSrc === null) {
      return 'imgtag-invalid-src';
    }

    $compiledWhitelist = self::compileListConfig('MoeImgTagWhitelist', $whiteList);
    $compiledBlacklist = self::compileListConfig('MoeImgTagBlacklist', $blackList);
    $compiledExceptions = self::compileListConfig('MoeImgTagBlacklistExceptions', $blackListExceptions);
    if ($compiledWhitelist === null || $compiledBlacklist === null || $compiledExceptions === null) {
      return 'imgtag-invalid-config';
    }

    // 判定规则：放行 = 通过白名单（白名单为空视为全部通过）且（未命中黑名单 或 命中黑名单例外）
    if ($compiledWhitelist !== [] && !self::matchParsedUrl($parsedSrc, $compiledWhitelist)) {
      return 'imgtag-not-whitelisted-src';
    }

    if ($compiledBlacklist !== [] && self::matchParsedUrl($parsedSrc, $compiledBlacklist)) {
      if ($compiledExceptions === [] || !self::matchParsedUrl($parsedSrc, $compiledExceptions)) {
        return 'imgtag-blacklisted-src';
      }
    }

    return null;
  }

  public static function validateConfig(): bool {
    $conf = MediaWikiServices::getInstance()->getMainConfig();
    $whiteListOk = self::compileListConfig('MoeImgTagWhitelist', $conf->get('MoeImgTagWhitelist')) !== null;
    $blackListOk = self::compileListConfig('MoeImgTagBlacklist', $conf->get('MoeImgTagBlacklist')) !== null;
    $exceptionsOk = self::compileListConfig(
      'MoeImgTagBlacklistExceptions',
      $conf->get('MoeImgTagBlacklistExceptions')
    ) !== null;
    return $whiteListOk && $blackListOk && $exceptionsOk;
  }

  private static function compileListConfig(string $configName, mixed $patterns): ?array {
    if (isset(self::$listConfigCache[$configName]) &&
        self::$listConfigCache[$configName]['raw'] === $patterns) {
      return self::$listConfigCache[$configName]['compiled'];
    }

    $compiled = null;
    if (!is_array($patterns)) {
      self::logConfigErrorOnce(
        $configName,
        "Invalid \$wg{$configName} configuration: expected array, got " . gettype($patterns)
      );
    } else {
      $compiled = [];
      foreach ($patterns as $index => $pattern) {
        $parsed = is_string($pattern) ? self::parsePattern($pattern) : null;
        if ($parsed === null) {
          self::logConfigErrorOnce(
            $configName,
            "Invalid pattern at index {$index} in \$wg{$configName}"
          );
          $compiled = null;
          break;
        }
        $compiled[] = $parsed;
      }
    }

    self::$listConfigCache[$configName] = [
      'raw' => $patterns,
      'compiled' => $compiled,
    ];

    return $compiled;
  }

  private static function logConfigErrorOnce(string $configName, string $message): void {
    $key = $configName . ':' . $message;
    if (isset(self::$loggedConfigErrors[$key])) {
      return;
    }
    self::$loggedConfigErrors[$key] = true;

    if (class_exists(\MediaWiki\Logger\LoggerFactory::class)) {
      \MediaWiki\Logger\LoggerFactory::getInstance('MoeImgTag')->error($message);
    } elseif (function_exists('wfLogWarning')) {
      wfLogWarning("[MoeImgTag] {$message}");
    }
  }

  /**
   * 检查给定的 URL 是否与指定的域名列表匹配
   *
   * @param string $url 要检查的 URL
   * @param array $patterns
   * 域名列表，其中每一项可能是以下情况之一：
   * - 主机名，如 'example.com'
   * - 带前导通配符的主机名，如 '*.example.com'
   * - 完整的 URL，如 'https://example.com'
   * - 带前导通配符的完整 URL，如 'https://*.example.com'
   * - 带有路径限定的 URL，如 'https://example.com/path'
   * - 带前导通配符的路径限定 URL，如 'https://*.example.com/path'
   *
   * 匹配的例子：
   * - 'example.com' 将匹配 'http://example.com'、'https://example.com'、或者任何位于 'example.com' 的网址如 'http://example.com/path/to/resource'。
   * - '*.example.com' 将匹配 'http://sub.example.com'、'https://another.sub.example.com'，但不会匹配 'example.com' 或 'example.org'。
   * - 'https://example.com' 将匹配 'https://example.com'，但不会匹配 'http://example.com' 或 'https://anotherdomain.com'。
   * - 'https://*.example.com' 将匹配 'https://sub.example.com'，但不会匹配 'http://example.com' 或 'https://anotherdomain.com'。
   * - 'https://example.com/path' 将匹配 'https://example.com/path/to/resource'，但不会匹配 'https://example.com/anotherpath'。
   * - 'https://*.example.com/path' 将匹配 'https://sub.example.com/path/to/resource'，但不会匹配 'https://example.com/anotherpath' 或 'http://sub.example.com/path/to/resource'。
   *
   * @return bool 如果 URL 匹配任意一个模式，则返回 true；否则返回 false
   */
  public static function checkUrlMatch(string $url, array $patterns): bool {
    $parsedUrl = self::parseHttpUrl($url);
    if ($parsedUrl === null) {
      return false;
    }

    foreach ($patterns as $pattern) {
      if (!is_string($pattern)) {
        continue;
      }
      $parsedPattern = self::parsePattern($pattern);
      if ($parsedPattern !== null && self::matchSinglePattern($parsedUrl, $parsedPattern)) {
        return true;
      }
    }

    return false;
  }

  private static function parseHttpUrl(string $url): ?array {
    if (preg_match('/[\x00-\x1f\x7f]/', $url)) {
      return null;
    }

    $url = trim($url);
    if ($url === '') {
      return null;
    }

    $splitPos = strcspn($url, '?#');
    $normalized = str_replace('\\', '/', substr($url, 0, $splitPos)) . substr($url, $splitPos);

    $parsed = parse_url($normalized);
    if ($parsed === false || !isset($parsed['host']) || $parsed['host'] === '') {
      return null;
    }

    $scheme = isset($parsed['scheme']) ? strtolower($parsed['scheme']) : '';
    if ($scheme !== '') {
      if ($scheme !== 'http' && $scheme !== 'https') {
        return null;
      }
    } elseif (!str_starts_with($normalized, '//')) {
      return null;
    }

    if (isset($parsed['port']) && ($parsed['port'] < 1 || $parsed['port'] > 65535)) {
      return null;
    }

    $host = self::canonicalizeHost($parsed['host'], false);
    if ($host === null) {
      return null;
    }

    return [
      'scheme' => $scheme,
      'host' => $host,
      'port' => $parsed['port'] ?? self::getDefaultPort($scheme),
      'path' => self::normalizePath($parsed['path'] ?? '/'),
    ];
  }

  private static function parsePattern(string $pattern): ?array {
    if (array_key_exists($pattern, self::$parsedPatternCache)) {
      return self::$parsedPatternCache[$pattern];
    }

    $result = self::parsePatternUncached($pattern);
    if (count(self::$parsedPatternCache) < self::MAX_PATTERN_CACHE_SIZE) {
      self::$parsedPatternCache[$pattern] = $result;
    }

    return $result;
  }

  private static function parsePatternUncached(string $pattern): ?array {
    $pattern = trim($pattern);
    if ($pattern === '' || preg_match('/[\x00-\x1f\x7f]/', $pattern)) {
      return null;
    }

    $hasScheme = strpos($pattern, '://') !== false;
    $isProtocolRelative = str_starts_with($pattern, '//');
    $parsed = parse_url(($hasScheme || $isProtocolRelative) ? $pattern : '//' . $pattern);
    if ($parsed === false || !isset($parsed['host']) || $parsed['host'] === '') {
      return null;
    }

    if (isset($parsed['user']) || isset($parsed['pass']) ||
        isset($parsed['query']) || isset($parsed['fragment'])) {
      return null;
    }

    $scheme = isset($parsed['scheme']) ? strtolower($parsed['scheme']) : null;
    if ($scheme !== null && $scheme !== 'http' && $scheme !== 'https') {
      return null;
    }

    if (isset($parsed['port']) && ($parsed['port'] < 1 || $parsed['port'] > 65535)) {
      return null;
    }

    $host = self::canonicalizeHost($parsed['host'], true);
    if ($host === null) {
      return null;
    }

    $rawPath = $parsed['path'] ?? '';
    if (strpos($rawPath, '*') !== false) {
      return null;
    }

    $path = null;
    if ($rawPath !== '' && $rawPath !== '/') {
      $normalizedPath = self::normalizePath(str_replace('\\', '/', $rawPath));
      if ($normalizedPath === '/') {
        return null;
      }
      $path = $normalizedPath;
    }

    return [
      'scheme' => $scheme,
      'isProtocolRelative' => $isProtocolRelative,
      'host' => $host,
      'wildcardSuffix' => str_starts_with($host, '*.') ? substr($host, 1) : null,
      'port' => $parsed['port'] ?? null,
      'path' => $path,
    ];
  }

  private static function matchParsedUrl(array $parsedUrl, array $compiledPatterns): bool {
    foreach ($compiledPatterns as $pattern) {
      if (self::matchSinglePattern($parsedUrl, $pattern)) {
        return true;
      }
    }
    return false;
  }

  private static function matchSinglePattern(array $parsedUrl, array $pattern): bool {
    if ($pattern['scheme'] !== null && $parsedUrl['scheme'] !== $pattern['scheme']) {
      return false;
    }

    $urlHost = $parsedUrl['host'];
    if ($pattern['wildcardSuffix'] !== null) {
      $suffix = $pattern['wildcardSuffix'];
      if (!str_ends_with($urlHost, $suffix) || strlen($urlHost) <= strlen($suffix)) {
        return false;
      }
    } elseif ($urlHost !== $pattern['host']) {
      return false;
    }

    $urlPort = $parsedUrl['port'];
    if ($pattern['port'] !== null) {
      if ($urlPort !== $pattern['port']) {
        return false;
      }
    } elseif ($pattern['scheme'] !== null) {
      if ($urlPort !== self::getDefaultPort($pattern['scheme'])) {
        return false;
      }
    } elseif ($pattern['isProtocolRelative']) {
      if ($parsedUrl['scheme'] !== '') {
        if ($urlPort !== self::getDefaultPort($parsedUrl['scheme'])) {
          return false;
        }
      } elseif ($urlPort !== null && !in_array($urlPort, [80, 443], true)) {
        return false;
      }
    }

    $patternPath = $pattern['path'];
    if ($patternPath !== null) {
      $urlPath = $parsedUrl['path'];
      if (str_ends_with($patternPath, '/')) {
        if (!str_starts_with($urlPath, $patternPath)) {
          return false;
        }
      } elseif ($urlPath !== $patternPath && !str_starts_with($urlPath, $patternPath . '/')) {
        return false;
      }
    }

    return true;
  }

  private static function canonicalizeHost(string $host, bool $allowWildcard = false): ?string {
    if ($host === '' || strlen($host) > self::MAX_RAW_HOST_LENGTH) {
      return null;
    }

    $host = strtolower(rawurldecode($host));
    if ($host === '' || strlen($host) > self::MAX_RAW_HOST_LENGTH) {
      return null;
    }

    // 通配符仅支持前导 *.，其他位置出现 * 一律视为非法规则
    if (strpos($host, '*') !== false) {
      if (!$allowWildcard || !str_starts_with($host, '*.')) {
        return null;
      }
      $rest = substr($host, 2);
      if ($rest === '' || $rest === '.' || strpos($rest, '*') !== false) {
        return null;
      }
    }

    if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
      $packed = @inet_pton(substr($host, 1, -1));
      return $packed === false ? null : '[' . inet_ntop($packed) . ']';
    }

    if (str_ends_with($host, '.')) {
      $host = substr($host, 0, -1);
    }
    if ($host === '' || strlen($host) > self::MAX_HOST_LENGTH || $host[0] === '.' ||
        str_ends_with($host, '.') || strpos($host, '..') !== false ||
        preg_match('/[\x00-\x1f\x7f\s\/\\\\@:?#\[\]<>^`{|}]/', $host)) {
      return null;
    }

    return $host;
  }

  private static function normalizePath(string $path): string {
    $trimmed = str_starts_with($path, '/') ? substr($path, 1) : $path;
    $segments = explode('/', $trimmed);
    $resolved = [];
    $lastIndex = count($segments) - 1;
    $endsWithSlash = false;

    foreach ($segments as $idx => $segment) {
      $lower = strtolower($segment);
      if ($lower === '.' || $lower === '%2e') {
        if ($idx === $lastIndex) {
          $endsWithSlash = true;
        }
        continue;
      }
      if ($lower === '..' || $lower === '%2e%2e' || $lower === '.%2e' || $lower === '%2e.') {
        array_pop($resolved);
        if ($idx === $lastIndex) {
          $endsWithSlash = true;
        }
        continue;
      }
      $resolved[] = $segment;
    }

    $normalized = '/' . implode('/', $resolved);
    if ($endsWithSlash && $normalized !== '/' && !str_ends_with($normalized, '/')) {
      $normalized .= '/';
    }

    return $normalized;
  }

  private static function getDefaultPort(string $scheme): ?int {
    return match ($scheme) {
      'http' => 80,
      'https' => 443,
      default => null,
    };
  }
}
