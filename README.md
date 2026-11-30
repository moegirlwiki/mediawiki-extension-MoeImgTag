# MoeImgTag

为高版本 MediaWiki 添加 `<img>` 标签支持。包含防 xss 攻击的过滤。

## 安装

```php
wfLoadExtension( 'MoeImgTag' );
```

## 使用方法

### 扩展标签

```html
<!-- 最小可用的示例 -->
<img src="https://example.com/image.jpg" />

<!-- 更多可用的属性 -->
<img
  src="https://example.com/image.jpg"
  class="my-class"
  style="width: 100%; height: auto;"
  loading="lazy"
  title="My Image"
  alt="My Image"
  width="400"
  height="300"
/>
```

> [!IMPORTANT]
> img 标签必须被正确闭合：`/>`

这种用法可以简单的在文章内嵌入行内外部图片。

但需注意，任何参数都会被当做纯文本解析，即你无法在参数中使用解析器函数或模板调用。如有需要，请使用解析器函数。

### 解析器函数

```plaintext
{{ #img: https://example.com/image.jpg }}
```

> 该函数可以认为是 `{{ #tag: img | src = https://example.com/image.jpg }}` 的语法糖。

你可以在参数中使用解析器函数或模板调用，例如：

```plaintext
{{ #img: {{ filepath: {{{1}}} }}
  | class = my-class {{{className|}}}
  | style = width: 100%; height: auto; {{{style|}}}
  | loading = {{{loading|lazy}}}
  | title = {{{title|}}}
  | alt = {{{alt|}}}
  | width = {{{width|}}}
  | height = {{{height|}}}
}}
```

## 配置项

### 黑名单 & 白名单

| 配置项 | 含义 |
| --- | --- |
| `$wgMoeImgTagWhitelist` | 非空时，只有匹配的 URL 可以加载；为空（默认 `[]`）时不做白名单限制 |
| `$wgMoeImgTagBlacklist` | 匹配的 URL 被拦截（默认 `[]`） |
| `$wgMoeImgTagBlacklistExceptions` | 黑名单的例外：匹配的 URL 不受黑名单拦截（默认 `[]`） |

判定规则：

```text
放行 = 通过白名单（白名单为空视为全部通过）
     且（未命中黑名单 或 命中黑名单例外）
```

> `$wgMoeImgTagBlacklistExceptions` 只能将命中 `$wgMoeImgTagBlacklist` 的 URL 放行，不能绕过 `$wgMoeImgTagWhitelist`。
> 本扩展校验 `<img>` 的初始 `src` URL，并移除 `srcset`。若图片服务器返回 HTTP 重定向，浏览器会自行跟随，重定向目标不受这些名单检查。

#### 规则格式

每个配置项的规则格式相同，支持以下写法（通配符仅支持主机名前导 `*.`）：

```php
$wgMoeImgTagWhitelist = [
    'example.com',
    '*.example.com',
    'https://example.com',
    'https://*.example.com',
    'https://example.com/only/allow/this/path',
];
```

- 仅允许 HTTP(S) 图片来源。主机名不区分大小写，`*.example.com` 匹配各级子域名，但不包含 `example.com` 自身。
- 图片 URL 和名单规则中的域名使用 ASCII。国际化域名请写成 Punycode（`xn--`），IPv4 地址请使用四段十进制写法，例如 `192.0.2.1`。
- 裸主机名可匹配任意端口，带协议或以 `//` 开头的规则默认匹配相应协议的默认端口。需要限定其他端口时，可在规则中显式指定。
- 路径区分大小写，按完整路径段匹配。例如 `/path` 匹配 `/path` 和 `/path/image.png`，不匹配 `/pathology`。查询参数和片段不参与匹配，规则中应省略它们。
- 路径比较会解码一层百分号编码的非保留字符，例如 `%61` 和 `a` 等价。配置的路径规则对该协议、主机和端口生效时，图片路径中的 `%2F` 和 `%5C` 会被拒绝。图片服务器自身的多层解码和 URL 重写由服务器处理。

#### 常见配置示例

```php
// 1. 仅放行白名单
$wgMoeImgTagWhitelist = [ $wgServer, '*.moegirl.org.cn' ];

// 2. 仅禁止黑名单
$wgMoeImgTagBlacklist = [ 'bad.example.com' ];

// 3. 黑名单基础上放行部分子域名/路径
$wgMoeImgTagBlacklist = [ '*.example.com' ];
$wgMoeImgTagBlacklistExceptions = [ 'good.example.com', 'https://cdn.example.com/public' ];

// 4. 白名单基础上屏蔽一部分
$wgMoeImgTagWhitelist = [ '*.example.com' ];
$wgMoeImgTagBlacklist = [ 'bad.example.com' ];
```

> [!TIP]
> 设置白名单的时候，别忘了把本站域名加上，最简单的方式是：

```php
$wgMoeImgTagWhitelist = [
    $wgServer,
    // ...
];
```

### 修复自闭合标签 (实验性)

```php
$wgMoeImgTagFixSelfClosing = true;
```

若开启此选项，扩展会尝试在解析文本前修复未闭合的 `<img>` 标签。

例如：`<img src="https://example.com/image.jpg">` 会被转换为 `<img src="https://example.com/image.jpg" />`。

虽然 HTML5 规范中 `<img>` 标签是可以自闭合的，但 wikitext 解析器并不认识这种写法，因此我们提供了这种曲线救国的方式。

有可能会导致一些意外的结果，因此默认情况下不开启。
