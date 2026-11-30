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
  private const URL_EDGE_WHITESPACE = " \t\r\n\v\f";
  private const ENCODED_PATH_SEPARATOR = '/%(?:2f|5c)/i';
  private const MAX_HOST_LENGTH = 253;
  private const MAX_RAW_HOST_LENGTH = 1024;
  private const MAX_PATTERN_CACHE_SIZE = 1024;
  private static array $loggedConfigErrors = [];
  private static array $parsedPatternCache = [];
  private static array $listConfigCache = [];

  public static function createImgElement(array $attribs = []) {
    $src = trim($attribs['src'] ?? '', self::URL_EDGE_WHITESPACE);

    // {{filepath:xxx|nowiki}} 可能会给出一个奇怪的 url，我们简单地处理一下
    if (strpos($src, '&#58;//') !== false) {
      // 替换 &#58; 为 :
      $src = str_replace('&#58;//', '://', $src);
    }
    $src = self::normalizeUrlSlashes($src);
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

    $loading = isset($attribs['loading']) && is_string($attribs['loading'])
      ? strtolower(trim($attribs['loading']))
      : '';
    $attribs = array_merge($attribs, [
      'src' => $src,
      'style' => $attribs['style'] ?? '',
      'class' => $attribs['class'] ?? '',
    ]);
    $attribs = Sanitizer::validateTagAttributes($attribs, 'img');
    // srcset 可覆盖已校验的 src，扩展只支持单一图片来源。
    unset($attribs['srcset']);

    // 如果没有设置 loading 属性，则默认为 lazy
    if ($loading === 'eager') {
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
    $src = trim($args['src'] ?? '', self::URL_EDGE_WHITESPACE);
    $class = isset($args['class']) ? $args['class'] : '';

    // 在某些极其抽象的使用场景下，src 会出现在 $input 中
    // 比如用户错写成 <img>$input</img> 或者 {{ #tag:img | $input }}
    // 不论如何，我们还是处理一下
    if (empty($src) && !empty($input)) {
      $src = trim($input, self::URL_EDGE_WHITESPACE);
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
      $pair = explode('=', $option, 2);
      $key = trim($pair[0]);
      if (isset($pair[1]) && $key === 'src') {
        $results[$key] = trim($pair[1], self::URL_EDGE_WHITESPACE);
      } else {
        $results[$key] = isset($pair[1]) ? trim($pair[1]) : true;
      }
    }
    return $results;
  }

  /**
   * 校验 <img src> 初始 URL 是否安全且符合黑白名单规则。
   * 注意：本扩展仅控制渲染输出到浏览器的初始 src URL，不代理请求也不跟踪服务端重定向。
   */
  public static function validateSrc($src = '') {
    $src = trim((string)$src, self::URL_EDGE_WHITESPACE);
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
    $src = trim($src, self::URL_EDGE_WHITESPACE);
    if (empty($src)) {
      return 'imgtag-empty-src';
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

    if (self::hasAmbiguousPath($parsedSrc, $compiledWhitelist, $compiledBlacklist)) {
      return 'imgtag-invalid-src';
    }

    // 判定规则：放行 = 通过白名单（白名单为空视为全部通过）且（未命中黑名单 或 命中黑名单例外）
    if ($compiledWhitelist !== [] && !self::matchParsedUrl($parsedSrc, $compiledWhitelist)) {
      return 'imgtag-not-whitelisted-src';
    }

    if (self::matchParsedUrl($parsedSrc, $compiledBlacklist)) {
      if (self::hasAmbiguousPath($parsedSrc, $compiledExceptions)) {
        return 'imgtag-invalid-src';
      }
      if (!self::matchParsedUrl($parsedSrc, $compiledExceptions)) {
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

    $compiledPatterns = [];
    foreach ($patterns as $pattern) {
      $parsedPattern = is_string($pattern) ? self::parsePattern($pattern) : null;
      if ($parsedPattern !== null) {
        $compiledPatterns[] = $parsedPattern;
      }
    }

    return !self::hasAmbiguousPath($parsedUrl, $compiledPatterns) && self::matchParsedUrl($parsedUrl, $compiledPatterns);
  }

  private static function parseHttpUrl(string $url): ?array {
    $parsed = self::parseUrlWithAuthority(self::normalizeUrlSlashes(trim($url, self::URL_EDGE_WHITESPACE)));
    if ($parsed === null) {
      return null;
    }

    $scheme = isset($parsed['scheme']) ? strtolower($parsed['scheme']) : '';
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

  private static function normalizeUrlSlashes(string $url): string {
    $pathEnd = strcspn($url, '?#');
    return str_replace('\\', '/', substr($url, 0, $pathEnd)) . substr($url, $pathEnd);
  }

  private static function parseUrlWithAuthority(string $url): ?array {
    if (preg_match('/[\x00-\x1f\x7f]/', rawurldecode($url)) ||
        !preg_match('~\A(?:https?:)?//([^/?#]+)~i', $url, $matches)) {
      return null;
    }

    // parse_url 接受带符号的端口。这里只允许十进制端口。
    $hostAndPort = substr(strrchr('@' . $matches[1], '@'), 1);
    if (!preg_match('/\A(?:\[[^\]]+\]|[^:\[\]]+)(?::[0-9]*)?\z/', $hostAndPort)) {
      return null;
    }

    $parsed = parse_url($url);
    if ($parsed === false || !isset($parsed['host']) ||
        (isset($parsed['port']) && ($parsed['port'] < 1 || $parsed['port'] > 65535))) {
      return null;
    }
    return $parsed;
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
    $pattern = trim($pattern, ' ');
    $hasScheme = preg_match('~\A[a-z][a-z0-9+.-]*://~i', $pattern);
    $isProtocolRelative = str_starts_with($pattern, '//');
    $parsed = self::parseUrlWithAuthority(($hasScheme || $isProtocolRelative) ? $pattern : '//' . $pattern);
    if ($parsed === null) {
      return null;
    }

    if (isset($parsed['user']) || isset($parsed['pass']) ||
        isset($parsed['query']) || isset($parsed['fragment'])) {
      return null;
    }

    $host = self::canonicalizeHost($parsed['host'], true);
    if ($host === null) {
      return null;
    }

    $rawPath = $parsed['path'] ?? '';
    if (str_contains($rawPath, '*')) {
      return null;
    }

    $path = null;
    if ($rawPath !== '' && $rawPath !== '/') {
      $path = self::normalizePath(str_replace('\\', '/', $rawPath));
      if ($path === '/' || preg_match(self::ENCODED_PATH_SEPARATOR, $path)) {
        return null;
      }
    }

    return [
      'scheme' => isset($parsed['scheme']) ? strtolower($parsed['scheme']) : null,
      'isProtocolRelative' => $isProtocolRelative,
      'host' => $host,
      'wildcardSuffix' => str_starts_with($host, '*.') ? substr($host, 1) : null,
      'port' => $parsed['port'] ?? null,
      'path' => $path,
    ];
  }

  private static function matchParsedUrl(array $parsedUrl, array $compiledPatterns): bool {
    foreach ($compiledPatterns as $pattern) {
      if (!self::matchSchemeHostAndPort($parsedUrl, $pattern)) {
        continue;
      }
      $path = $pattern['path'];
      if ($path === null || $parsedUrl['path'] === $path ||
          str_starts_with($parsedUrl['path'], str_ends_with($path, '/') ? $path : $path . '/')) {
        return true;
      }
    }
    return false;
  }

  private static function hasAmbiguousPath(array $parsedUrl, array ...$lists): bool {
    if (!preg_match(self::ENCODED_PATH_SEPARATOR, $parsedUrl['path'])) {
      return false;
    }
    foreach ($lists as $patterns) {
      foreach ($patterns as $pattern) {
        // 图片服务器可能将编码的斜杠或反斜杠解释为路径分隔符。
        if ($pattern['path'] !== null && self::matchSchemeHostAndPort($parsedUrl, $pattern)) {
          return true;
        }
      }
    }
    return false;
  }

  private static function matchSchemeHostAndPort(array $parsedUrl, array $pattern): bool {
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
      return $urlPort === $pattern['port'];
    }
    if ($pattern['scheme'] === null && !$pattern['isProtocolRelative']) {
      return true;
    }
    $defaultPort = self::getDefaultPort($parsedUrl['scheme']);
    return $defaultPort === null ? in_array($urlPort, [null, 80, 443], true) : $urlPort === $defaultPort;
  }

  private static function canonicalizeHost(string $host, bool $allowWildcard = false): ?string {
    if ($host === '' || strlen($host) > self::MAX_RAW_HOST_LENGTH) {
      return null;
    }

    if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
      $ip = substr($host, 1, -1);
      if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
        return null;
      }
      $packed = inet_pton($ip);
      if ($packed === false) {
        return null;
      }
      // 将 IPv4-mapped IPv6（::ffff:0:0/96）归一化为四段十进制 IPv4，防止绕过 IPv4 黑名单
      if (str_starts_with($packed, "\0\0\0\0\0\0\0\0\0\0\xff\xff")) {
        return inet_ntop(substr($packed, 12, 4));
      }
      return '[' . inet_ntop($packed) . ']';
    }

    $wildcard = $allowWildcard && str_starts_with($host, '*.');
    $host = strtolower(rawurldecode($wildcard ? substr($host, 2) : $host));
    if (str_ends_with($host, '.')) {
      $host = substr($host, 0, -1);
    }
    if ($host === '' || strlen($host) > self::MAX_HOST_LENGTH || $host[0] === '.' ||
        str_ends_with($host, '.') || strpos($host, '..') !== false ||
        preg_match('/[^\x21-\x7e]|[\/\\\\%*@:?#\[\]<>^`{|}]/', $host)) {
      return null;
    }

    // 浏览器会将以数字结尾的主机按 IPv4 解析。只接受标准四段十进制写法。
    if (preg_match('/(?:\A|\.)(?:[0-9]+|0x[0-9a-f]*)\z/', $host) &&
        ($wildcard || filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false)) {
      return null;
    }

    return $wildcard ? '*.' . $host : $host;
  }

  private static function normalizePath(string $path): string {
    $path = preg_replace_callback('/%([0-9a-f]{2})/i', static function (array $match): string {
      $char = chr(hexdec($match[1]));
      return str_contains('ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-._~', $char)
        ? $char
        : strtoupper($match[0]);
    }, $path);
    $trimmed = str_starts_with($path, '/') ? substr($path, 1) : $path;
    $segments = explode('/', $trimmed);
    $resolved = [];
    $lastIndex = count($segments) - 1;
    foreach ($segments as $idx => $segment) {
      if ($segment === '..') {
        array_pop($resolved);
      } elseif ($segment !== '.') {
        $resolved[] = $segment;
        continue;
      }
      if ($idx === $lastIndex) {
        $resolved[] = '';
      }
    }

    return '/' . implode('/', $resolved);
  }

  private static function getDefaultPort(string $scheme): ?int {
    return match ($scheme) {
      'http' => 80,
      'https' => 443,
      default => null,
    };
  }
}
