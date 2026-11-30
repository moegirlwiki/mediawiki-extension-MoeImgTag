<?php

namespace Moegirl\ImgTag\Tests;

use Moegirl\ImgTag\Renderer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

if (!class_exists(Renderer::class)) {
  require_once __DIR__ . '/../../includes/Renderer.php';
}

/**
 * @covers \Moegirl\ImgTag\Renderer
 */
#[CoversClass(Renderer::class)]
class RendererTest extends TestCase {
  /**
   * @dataProvider provideCheckUrlMatchCases
   */
  #[DataProvider('provideCheckUrlMatchCases')]
  public function testCheckUrlMatch(string $url, array $patterns, bool $expected): void {
    $this->assertSame($expected, Renderer::checkUrlMatch($url, $patterns));
  }

  public static function provideCheckUrlMatchCases(): array {
    return [
      // #4 安全绕过用例与基础主机匹配
      'issue4 substring bypass rejected' => [
        'https://mobile.moegirl.org.cn.example.com/a.png',
        ['*.moegirl.org.cn'],
        false,
      ],
      'issue4 suffix concatenation rejected' => [
        'https://evilmoegirl.org.cn/a.png',
        ['*.moegirl.org.cn'],
        false,
      ],
      'issue4 https wildcard works' => [
        'https://img.example.com/a.png',
        ['https://*.example.com'],
        true,
      ],
      'exact host matches http and https' => [
        'http://example.com/path/to/img.png',
        ['example.com'],
        true,
      ],
      'exact host does not match subdomain' => [
        'https://sub.example.com/img.png',
        ['example.com'],
        false,
      ],
      'exact host does not match suffix domain' => [
        'https://notexample.com/img.png',
        ['example.com'],
        false,
      ],

      // 通配符前导 *. 语义
      'wildcard does not match root domain' => [
        'https://example.com/img.png',
        ['*.example.com'],
        false,
      ],
      'wildcard matches single-level subdomain' => [
        'https://sub.example.com/img.png',
        ['*.example.com'],
        true,
      ],
      'wildcard matches multi-level subdomain' => [
        'https://a.b.c.example.com/img.png',
        ['*.example.com'],
        true,
      ],
      'non-leading wildcard pattern rejected' => [
        'https://evilmoegirl.org.cn/a.png',
        ['*moegirl.org.cn'],
        false,
      ],
      'middle wildcard pattern rejected' => [
        'https://a.cdn.b.example.com/a.png',
        ['*.cdn.*.example.com'],
        false,
      ],
      'bare wildcard rejected' => [
        'https://example.com/a.png',
        ['*'],
        false,
      ],
      'trailing-dot wildcard *. rejected' => [
        'https://example.com/a.png',
        ['*.'],
        false,
      ],
      'encoded asterisk is not a wildcard marker' => [
        'https://sub.example.com/a.png',
        ['%2A.example.com'],
        false,
      ],
      'wildcard in path pattern rejected' => [
        'https://example.com/path/img.png',
        ['https://example.com/path/*'],
        false,
      ],

      // 协议限定
      'scheme-qualified pattern matches matching scheme' => [
        'https://example.com/img.png',
        ['https://example.com'],
        true,
      ],
      'scheme-qualified pattern rejects different scheme' => [
        'http://example.com/img.png',
        ['https://example.com'],
        false,
      ],
      'wildcard with scheme rejects different scheme' => [
        'http://sub.example.com/img.png',
        ['https://*.example.com'],
        false,
      ],
      'non-http scheme url rejected' => [
        'ftp://example.com/img.png',
        ['example.com'],
        false,
      ],
      'encoded control character in source rejected' => [
        'https://example.com/img.png%0A',
        ['example.com'],
        false,
      ],
      'leading control character in pattern rejected' => [
        'https://example.com/img.png',
        ["\texample.com"],
        false,
      ],

      // 路径段前缀匹配
      'path prefix matches exact path' => [
        'https://example.com/path',
        ['https://example.com/path'],
        true,
      ],
      'path prefix matches nested path' => [
        'https://example.com/path/to/resource.png',
        ['https://example.com/path'],
        true,
      ],
      'path prefix does not match partial segment (/pathology)' => [
        'https://example.com/pathology/img.png',
        ['https://example.com/path'],
        false,
      ],
      'path prefix with trailing slash matches nested path' => [
        'https://example.com/path/img.png',
        ['https://example.com/path/'],
        true,
      ],
      'path prefix with trailing slash does not match bare segment' => [
        'https://example.com/path',
        ['https://example.com/path/'],
        false,
      ],
      'dot-segment traversal cannot escape path prefix' => [
        'https://example.com/path/../other/img.png',
        ['https://example.com/path'],
        false,
      ],
      'encoded dot-segment traversal cannot escape path prefix' => [
        'https://example.com/path/%2e%2e/other/img.png',
        ['https://example.com/path'],
        false,
      ],
      'double slashes remain distinct from single slash' => [
        'https://example.com/a//b/img.png',
        ['https://example.com/a/b'],
        false,
      ],
      'terminal single dot preserves the empty path segment' => [
        'https://example.com/a//.',
        ['https://example.com/a//'],
        true,
      ],
      'terminal encoded double dot preserves the empty path segment' => [
        'https://example.com/a//b/.%2E',
        ['https://example.com/a//'],
        true,
      ],
      'query and fragment do not affect path matching' => [
        'https://example.com/path/img.png?key=%2F&key=%5c#section',
        ['https://example.com/path'],
        true,
      ],
      'unreserved encoding in a pattern matches a literal path' => [
        'https://example.com/path/img.png',
        ['https://example.com/%70ath'],
        true,
      ],
      'encoded reserved punctuation is distinct from a literal delimiter' => [
        'https://example.com/path/part%3bname.png',
        ['https://example.com/path/part;name.png'],
        false,
      ],
      'encoded separators are rejected when any matching rule checks a path' => [
        'https://example.com/path/part%5cname.png',
        ['example.com', 'https://example.com/path'],
        false,
      ],
      'backslash in authority normalized before matching' => [
        'https://example.com\\evil.com/img.png',
        ['evil.com'],
        false,
      ],

      // 大小写敏感性
      'scheme and host are case-insensitive' => [
        'HTTPS://SUB.EXAMPLE.COM/path/img.png',
        ['https://*.Example.com/path'],
        true,
      ],
      'path matching is case-sensitive' => [
        'https://example.com/Path/img.png',
        ['https://example.com/path'],
        false,
      ],

      // 端口处理
      'bare host matches non-default port' => [
        'http://example.com:8080/img.png',
        ['example.com'],
        true,
      ],
      'scheme-qualified pattern without port rejects non-default port' => [
        'https://example.com:8443/img.png',
        ['https://example.com'],
        false,
      ],
      'scheme-qualified pattern without port matches explicit default port' => [
        'https://example.com:443/img.png',
        ['https://example.com'],
        true,
      ],
      'explicit port pattern matches matching port' => [
        'https://example.com:8443/img.png',
        ['https://example.com:8443'],
        true,
      ],
      'explicit port pattern rejects different port' => [
        'https://example.com:9000/img.png',
        ['https://example.com:8443'],
        false,
      ],
      'signed source port rejected' => [
        'https://example.com:+443/img.png',
        ['https://example.com'],
        false,
      ],
      'signed pattern port rejected' => [
        'https://example.com:8443/img.png',
        ['https://example.com:+8443'],
        false,
      ],
      'largest allowed port works with explicit pattern port' => [
        'https://example.com:65535/img.png',
        ['https://example.com:65535'],
        true,
      ],
      'out of range port rejected even for a bare pattern' => [
        'https://example.com:65536/img.png',
        ['example.com'],
        false,
      ],
      'protocol-relative pattern without port rejects non-default port' => [
        '//example.com:8080/img.png',
        ['//example.com'],
        false,
      ],
      'protocol-relative pattern without port matches scheme-less default' => [
        '//example.com/img.png',
        ['//example.com'],
        true,
      ],
      'protocol-relative pattern honors the default port of an explicit scheme' => [
        'https://example.com:80/img.png',
        ['//example.com'],
        false,
      ],
      'bracketed IPv4 is not an IPv6 literal' => [
        'https://[127.0.0.1]/img.png',
        ['[127.0.0.1]'],
        false,
      ],
      'IPv6 spelling does not affect port-qualified host matching' => [
        'https://[2001:0DB8:0:0:0:0:0:1]:8443/img.png',
        ['https://[2001:db8::1]:8443'],
        true,
      ],
      'IPv4-mapped IPv6 matches IPv4 rule' => [
        'https://[::ffff:192.0.2.1]/img.png',
        ['192.0.2.1'],
        true,
      ],
      'IPv6 loopback does not match IPv4 rule' => [
        'https://[::1]/img.png',
        ['0.0.0.1'],
        false,
      ],
      'canonical IPv4 matches a standard literal rule' => [
        'https://192.0.2.1/img.png',
        ['192.0.2.1'],
        true,
      ],
      'punycode host matches a standard ASCII rule' => [
        'https://XN--BCHER-KVA.example/img.png',
        ['xn--bcher-kva.example'],
        true,
      ],
    ];
  }

  /**
   * @dataProvider provideValidateSrcAgainstListsCases
   */
  #[DataProvider('provideValidateSrcAgainstListsCases')]
  public function testValidateSrcAgainstLists(
    string $src,
    mixed $whiteList,
    mixed $blackList,
    mixed $blackListExceptions,
    ?string $expectedErrorKey
  ): void {
    $this->assertSame(
      $expectedErrorKey,
      Renderer::validateSrcAgainstLists($src, $whiteList, $blackList, $blackListExceptions)
    );
  }

  public static function provideValidateSrcAgainstListsCases(): array {
    return [
      'empty lists allow normal http url' => [
        'https://example.com/img.png',
        [],
        [],
        [],
        null,
      ],
      'empty lists allow url containing .. segment' => [
        'https://example.com/a/../b.png',
        [],
        [],
        [],
        null,
      ],
      'empty src rejected' => [
        '   ',
        [],
        [],
        [],
        'imgtag-empty-src',
      ],
      'dangerous scheme rejected' => [
        'javascript:alert(1)',
        [],
        [],
        [],
        'imgtag-invalid-src',
      ],
      'url-encoded dangerous scheme rejected' => [
        '%6aavascript:alert(1)',
        [],
        [],
        [],
        'imgtag-invalid-src',
      ],
      'source may be surrounded by template whitespace' => [
        "\t\r\n https://example.com/img.png\n\t",
        ['example.com'],
        [],
        [],
        null,
      ],
      'internal control character in url rejected' => [
        "https://example.\ncom/img.png",
        ['example.com'],
        [],
        [],
        'imgtag-invalid-src',
      ],
      'non-whitespace control character at end of url rejected' => [
        "https://example.com/img.png\0",
        ['example.com'],
        [],
        [],
        'imgtag-invalid-src',
      ],
      'Unicode host rejected before applying a blacklist' => [
        'https://ｅｘａｍｐｌｅ.com/img.png',
        [],
        ['example.com'],
        [],
        'imgtag-invalid-src',
      ],
      'percent-encoded Unicode host rejected' => [
        'https://example%E3%80%82com/img.png',
        [],
        ['example.com'],
        [],
        'imgtag-invalid-src',
      ],
      'single-integer IPv4 rejected' => [
        'https://3221225985/img.png',
        [],
        ['192.0.2.1'],
        [],
        'imgtag-invalid-src',
      ],
      'abbreviated IPv4 rejected' => [
        'https://192.0.513/img.png',
        [],
        ['192.0.2.1'],
        [],
        'imgtag-invalid-src',
      ],
      'hexadecimal IPv4 rejected' => [
        'https://0xc0.0.2.1/img.png',
        [],
        ['192.0.2.1'],
        [],
        'imgtag-invalid-src',
      ],
      'octal IPv4 configuration rejected' => [
        'https://192.0.2.1/img.png',
        [],
        ['0300.0.2.1'],
        [],
        'imgtag-invalid-config',
      ],
      'IPv4-mapped IPv6 dotted form blocked by IPv4 blacklist' => [
        'http://[::ffff:127.0.0.1]/img.png',
        [],
        ['127.0.0.1'],
        [],
        'imgtag-blacklisted-src',
      ],
      'IPv4-mapped IPv6 hex form blocked by IPv4 blacklist' => [
        'http://[0:0:0:0:0:ffff:7f00:0001]/img.png',
        [],
        ['127.0.0.1'],
        [],
        'imgtag-blacklisted-src',
      ],
      'IPv4 blocked by IPv4-mapped IPv6 blacklist rule' => [
        'http://127.0.0.1/img.png',
        [],
        ['[::ffff:127.0.0.1]'],
        [],
        'imgtag-blacklisted-src',
      ],
      'whitelist only allows matching url' => [
        'https://sub.moegirl.org.cn/a.png',
        ['*.moegirl.org.cn'],
        [],
        [],
        null,
      ],
      'whitelist only rejects non-matching url' => [
        'https://other.com/a.png',
        ['*.moegirl.org.cn'],
        [],
        [],
        'imgtag-not-whitelisted-src',
      ],
      'blacklist only blocks matching url' => [
        'https://bad.example.com/a.png',
        [],
        ['bad.example.com'],
        [],
        'imgtag-blacklisted-src',
      ],
      'blacklist matches when a source encodes an unreserved path character' => [
        'https://example.com/%70rivate/img.png',
        [],
        ['https://example.com/private'],
        [],
        'imgtag-blacklisted-src',
      ],
      'whitelist rejects ambiguous path traversal' => [
        'https://example.com/public/..%2fimage.png',
        ['https://example.com/public'],
        [],
        [],
        'imgtag-invalid-src',
      ],
      'blacklist also rejects ambiguous path separators' => [
        'https://example.com/private%5cimage.png',
        [],
        ['https://example.com/private'],
        [],
        'imgtag-invalid-src',
      ],
      'path rules on other hosts leave encoded path data usable' => [
        'https://example.com/images/a%2Fb.png',
        ['example.com'],
        ['https://other.example.com/private'],
        [],
        null,
      ],
      'unused blacklist exception does not restrict encoded path data' => [
        'https://example.com/images/a%2Fb.png',
        ['example.com'],
        [],
        ['https://example.com/public'],
        null,
      ],
      'blacklist exception rejects encoded path separators' => [
        'https://example.com/public/a%2Fb.png',
        [],
        ['example.com'],
        ['https://example.com/public'],
        'imgtag-invalid-src',
      ],
      'encoded separator in a configured path is invalid' => [
        'https://example.com/public/img.png',
        ['https://example.com/public%2Fimg.png'],
        [],
        [],
        'imgtag-invalid-config',
      ],
      'whitelist + blacklist: whitelist passes but blacklist blocks' => [
        'https://bad.example.com/a.png',
        ['*.example.com'],
        ['bad.example.com'],
        [],
        'imgtag-blacklisted-src',
      ],
      'blacklist + exceptions: exception rescues blacklisted url' => [
        'https://cdn.example.com/public/a.png',
        [],
        ['*.example.com'],
        ['https://cdn.example.com/public'],
        null,
      ],
      'blacklist + exceptions: non-matching path still blocked' => [
        'https://cdn.example.com/private/a.png',
        [],
        ['*.example.com'],
        ['https://cdn.example.com/public'],
        'imgtag-blacklisted-src',
      ],
      'all lists match: exception permits a whitelisted source' => [
        'https://cdn.example.com/public/a.png',
        ['*.example.com'],
        ['cdn.example.com'],
        ['https://cdn.example.com/public'],
        null,
      ],
      'blacklist exceptions cannot bypass whitelist' => [
        'https://evil.com/a.png',
        ['*.example.com'],
        ['evil.com'],
        ['evil.com'],
        'imgtag-not-whitelisted-src',
      ],
      'falsey non-array config fails closed' => [
        'https://example.com/a.png',
        false,
        [],
        [],
        'imgtag-invalid-config',
      ],
      'non-string blacklist item fails closed' => [
        'https://example.com/a.png',
        [],
        [123],
        [],
        'imgtag-invalid-config',
      ],
      'malformed wildcard *. in exceptions fails closed' => [
        'https://example.com/a.png',
        [],
        [],
        ['*.'],
        'imgtag-invalid-config',
      ],
    ];
  }
}
