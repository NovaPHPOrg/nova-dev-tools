# `src`（nova-dev-tools CLI）代码审计报告

审计基线：`d1287bf`，2026-12-12。范围为 `src/` 下 25 个源文件约 3900 行（不含子模块 `src/nova/framework`、Windows 运行时 `src/win`），外加 `build.php`。检查了命令分发、exec/execStream 进程调用、GitHub 列表拉取与缓存、config 双源读写、plugin/ui 安装卸载联动、test 执行、build 打包、serve 启动这些数据流。以下是有证据的发现，不声称逐行形式化验证。本次仅生成报告，未修改业务代码。

## 需求理解

找出重复实现、单行转发、无效防御代码和可能破坏现有行为的 bug，并给出最小、兼容的修正顺序。

## 核心判断

**值得做。** 最严重的真实问题不是风格：`serve start --open` 读的端口键和用户配置里的端口键不是同一个（`workerman.port` vs 顶层 `port`），以及版本号在 `src/config.php`（1.0.0）与 `package.json`（2.0.0）两处分叉——用户已经能看到错误结果。

## 关键问题

* **数据结构：** 版本号有两份（config.php / package.json）且已分叉；端口默认值有三份（ServeCommand 兜底 10211、两个 config 模板 10211、Dockerfile/compose 9528）。
* **复杂度：** 最大复杂度来自 `PluginManager` 与 `UiManager` 的 add/remove 结构复制，加上 `package.php` 的 require/ui_require 递归，两份已开始语义分叉。
* **最大风险：** `--open` 打开错误端口；`if (!$exec(...))` 把「成功但 stdout 为空」误报为失败。

## 详细发现

### 一、重复实现，优先处理

1. **[P2] 版本号有两个来源且已分叉。** [`src/config.php`](src/config.php#L3) 是 `1.0.0`，[`package.json`](package.json#L4) 是 `2.0.0`；`php src/start.php version` 实测输出 `v1.0.0`。同一事实两处维护，发布时必然漏改一处。最小方案：确定单一事实源（建议 package.json 或 tag），另一处由 build 流程同步；不要新造版本注入机制。
2. **[P2] 端口默认值三处分叉。** [`ServeCommand.php`](src/commands/serve/ServeCommand.php#L93) 兜底 `10211`、[`src/init/project/src/config.php`](src/init/project/src/config.php#L11) 模板 `10211`、[`DockerCommand.php`](src/commands/docker/DockerCommand.php#L63) Dockerfile `EXPOSE 9528` 与 compose `9528:9528`。若 workerman 实际监听 config 的 `port`，Docker 路径端口映射就是错的（workerman 子模块未在本地初始化，`workerman.sh` 无法核实，见 bug 2）。最小方案：核实 workerman.sh 读哪个键后，把 Dockerfile/compose 的 9528 对齐为同一默认值。
3. **[P3] `PluginManager` 与 `UiManager` 的 add/remove 结构复制。** [`PluginManager.php`](src/commands/plugin/PluginManager.php#L89) 与 [`UiManager.php`](src/commands/ui/UiManager.php#L70)：fetch→校验→装子模块→include package.php→merge/remove_keys→递归 require，控制流逐段相同；语义已分叉（plugin 多 `ui_require` 与 `buildPluginRepoName` 前缀）。目前只有两处，按 Rule of Three 允许保留。最小方案：暂不合并；第三处出现时再抽 `RemoteManager` 上的模板方法。
4. **[P3] `resolveTemplateDir` 与 `resolveResource` 逐字重复。** [`BaseCommand.php`](src/commands/BaseCommand.php#L143) 与 [`BaseCommand.php`](src/commands/BaseCommand.php#L163)：仅 `is_dir`/`is_file` 一字之差，其余（normalize、toolPath、externalResourceBases 回退）完全相同。最小方案：合并为一个私有 `resolve(string $relative, bool $asDir)`，两个公开方法各一行转发；或接受这两处复制。

### 二、单行包装与空层

5. **[P3] `BaseCommand::prompt` 是纯转发。** [`BaseCommand.php`](src/commands/BaseCommand.php#L74) 直接 `return Output::prompt(...)`，零语义。调用点：`InitCommand` 4 处、`DockerCommand` 1 处。属子类便利别名，调用方依赖存在——可内联，不单开重构提交。
6. **[P3] `Output::write` / `Output::badge` / `Output::box` 零调用。** [`Output.php`](src/console/Output.php#L44)、[`Output.php`](src/console/Output.php#L163)、[`Output.php`](src/console/Output.php#L252)。全仓库 grep 无调用点，死代码，可删。
7. **[P3] `liveLogBegin` / `liveLog` / `liveLogEnd` / `terminalWidth` 整块零调用。** [`Output.php`](src/console/Output.php#L334)–[`Output.php`](src/console/Output.php#L410) 约 80 行滚动日志实现，无任何调用方（serve 用的是 `execStream`）。死代码，可删；若为将来预留，属「以后可能用到」，按本仓库惯例应删。
8. **保留项（不算包装）：** `RemoteManager::installRepoSubmodule`（3 个调用点，隐藏 URL 拼接，Rule of Three 成立）；`execSafe`（封装 ignoreError + 字符串归一，有真实语义）。

### 三、无效防御及吞错

9. **[P3] `ConsoleColor::apply` 的 `!is_array($style)` 不可达。** [`ConsoleColor.php`](src/console/ConsoleColor.php#L122)：签名已是 `array|string`，且上面刚做过 `is_string` 归一，`!is_array` 分支永远走不到。契约：PHP 类型系统已保证。最小删法：删掉该 if 与 `InvalidArgumentException`。
10. **[P2] `Output::apply` 吞掉所有异常。** [`Output.php`](src/console/Output.php#L26)：`catch (\Exception)` 后返回原文。契约：样式表内部维护，非法样式名是编码错误。吞错掩盖了样式名拼写错误（写错不报错、只是没颜色）。但意图是「颜色不弄崩 CLI」，可接受；最小方案：catch 收窄为 `InvalidStyleException`，让类型错误暴露。
11. **[P3] `GitCommand` 与 `UpdateCommand` 对 exec 结果的防御写法不一致。** [`GitCommand.php`](src/commands/GitCommand.php#L47) 用 `exec(...) ?: ''`，[`UpdateCommand.php`](src/commands/update/UpdateCommand.php#L21) 直接 `trim($this->exec(...))`。后者在 exec 返回 `false` 时依赖 `false → ''` 的隐式转换才没炸。最小方案：统一为 `?: ''` 或 `is_string` 判断。

### 四、可能存在的 bug，按影响排序

12. **[P2，代码路径明确] `serve start --open` 读错端口键。** [`ServeCommand.php`](src/commands/serve/ServeCommand.php#L96) 读 `$config['workerman']['port']`，但 config 模板里端口是顶层键 `'port' => 10211`（[`src/init/project/src/config.php`](src/init/project/src/config.php#L11)），`workerman` 节点只有在 workerman 插件 package.php 合并出独立节点文件时才存在。用户改顶层 `port` 后 `--open` 仍打开 10211。最小修法：先读顶层 `port`，存在即用；再回落 `workerman.port`；最后兜底。要补的测试：改 config 端口后断言 openUI 拼出的 URL。
13. **[P2，待确认边界] Dockerfile/compose 端口与默认端口分叉。** [`DockerCommand.php`](src/commands/docker/DockerCommand.php#L63) `EXPOSE 9528`、compose `9528:9528`，而 config 默认 `port` 为 10211。workerman 子模块未在本地初始化，`workerman.sh` 读哪个键无法核实。若监听 config `port`，容器内端口映射错误，`docker compose up` 后访问不到。最小修法：核实后对齐数值；不要引入端口配置项。
14. **[P2，代码路径明确] `if (!$this->exec(...))` 把空 stdout 的成功误判为失败。** [`GitCommand.php`](src/commands/GitCommand.php#L56)（git pull）、[`GitCommand.php`](src/commands/GitCommand.php#L161)（deinit）、[`GitCommand.php`](src/commands/GitCommand.php#L168)（git rm）、[`UpdateCommand.php`](src/commands/update/UpdateCommand.php#L29)。exec 成功返回 stdout 字符串；stdout 为 `""` 或 `"0"` 时 falsy，走「Failed」分支。同文件 [`GitCommand.php`](src/commands/GitCommand.php#L137) 的 addSubmodule 已正确使用 `=== false`。最小修法：全部统一为 `=== false` 判断。
15. **[P3，代码路径明确] `BuildCommand` 构造器不检查 package.json。** [`BuildCommand.php`](src/commands/build/BuildCommand.php#L17)：文件缺失时 `json_decode(false)` → null → `null['name']` 取值告警，随后 `strrpos(null)` 在 8.1+ 触发 deprecation。最小修法：缺失时报错退出，与 `build.php` 的 `src/ not found` 处理一致。
16. **[P3，待确认边界] `ltrim($path, './')` 按字符集裁剪。** [`GitCommand.php`](src/commands/GitCommand.php#L122)：`ltrim` 第二参是字符列表，会剥掉任意前导 `.` 和 `/`。当前调用方传 `./src/...` 结果正确；但形如 `.tools` 的路径会被裁成 `tools`。[`GitCommand.php`](src/commands/GitCommand.php#L174) 同。最小修法：改 `preg_replace('#^\./#', '', $path)`。
17. **[P3，代码路径明确] `getcwd()` 与 `$this->workingDir` 双源。** [`PluginManager.php`](src/commands/plugin/PluginManager.php#L110)、[`PluginManager.php`](src/commands/plugin/PluginManager.php#L139)、[`UiManager.php`](src/commands/ui/UiManager.php#L91)、[`UiManager.php`](src/commands/ui/UiManager.php#L111) 用 `getcwd()` 拼 package.php 路径，而安装路径用 `workingDir`。今天二者相同（start.php 里 `workingDir = getcwd()`），但 [`RemoteManager.php`](src/commands/RemoteManager.php#L35) 的注释已说明「必须用绝对路径」的教训。最小修法：四处改 `$this->baseCommand->workingDir`。
18. **[P3] CI 用 PHP 8.2 构建，代码用了 8.3 特性。** [`ConsoleColor.php`](src/console/ConsoleColor.php#L14) 的 `const int` 是 8.3 语法；[`build.yml`](.github/workflows/build.yml) `php-version: '8.2'`。phar 打包不加载类所以 CI 能过，但 8.2 运行时跑 phar 会解析失败。最小修法：CI 升到 8.3，与 `start.php` 的版本检查对齐。
19. **[P3] `Output::banner` 宽度按 `mb_strlen` 算、`str_pad` 按字节算。** [`Output.php`](src/console/Output.php#L61)：标题含中文时边框错位。当前标题是 ASCII，未触发。最小修法：如要支持中文标题，pad 前用带长度换算的方式；否则不加。
20. **[P3] `TestCase` 用 Reflection 实例化。** [`TestCase.php`](src/commands/test/TestCase.php#L56)：`include_once` 之后类已定义，`(new \ReflectionClass(...))->newInstance()` 与直接 `new` 等价，多绕一层。最小修法：直接 `new`。

## Linus 式方案

1. 先修用户可见的两条：`--open` 端口键（发现 12）与版本号分叉（发现 1）；顺手把 `!== false` 判断统一（发现 14）。
2. 删零调用死代码：`write`/`badge`/`box`/`liveLog*` 整块（发现 6、7）。
3. Dockerfile 端口待 workerman.sh 核实后对齐（发现 13）；`getcwd()` 四处改 `workingDir`（发现 17）。不要为 Plugin/Ui 复制引入 Service/Manager/Factory，第二处复制在 Rule of Three 容忍范围内。

## 代码检查

**语法：** ✅ `php -l` 全部 25 个文件 + `build.php` 无错误；`php src/start.php version|help|badcmd`、`php nova.phar version` 实测通过（版本输出 v1.0.0，证实发现 1）。

**逻辑：** ⚠️ 未闭环的错误路径：`exec` 返回值 falsy 判定（发现 14）、openUI 端口键（发现 12）、BuildCommand 缺文件（发现 15）。`plugin add/remove`、`serve start` 未实跑（需网络与 workerman 子模块）。

**兼容性：** ✅ 本次未改代码。修复时必须保持：`BaseCommand::exec` 的 `bool|string` 返回契约、`Output` 全部静态方法签名、`src/config.php` 双源目录布局、命令名解析规则（`start.php` 去连字符 + ucfirst）。

验证记录：`php -l` 26/26 通过；CLI 冒烟 4 条命令通过；无测试套件可跑（`tests/` 目录属 init 模板，本仓库自身无测试）。复现手段：发现 1 已实跑确认；发现 12/14 为路径审计；发现 13 待 workerman 子模块。

## 过度设计

**🟢 极简。** 无外部依赖、无 DI 容器、Manager 分层薄。唯二越界：`Output` 里 80 行零调用的 liveLog 滚动渲染，和 `TestCase` 的 Reflection 实例化。

## 冗余

* **无意义函数：** `BaseCommand::prompt`（纯转发，有调用方，可内联）；`Output::write`、`Output::badge`、`Output::box`（零调用）。
* **无意义类：** 未发现（`InvalidStyleException` 有真实抛出点）。
* **无意义抽象：** 未发现。
* **无意义判空：** `ConsoleColor::apply` 的 `!is_array`（不可达）。
* **无意义转换：** `TestCase` 的 Reflection newInstance（直接 new 即可）。
* **无意义异常处理：** `Output::apply` 的全量 catch（应收窄为 InvalidStyleException）。
* **可删除代码：** `liveLogBegin`/`liveLog`/`liveLogEnd`/`terminalWidth` 整块（约 80 行，零调用）。

## 致命问题

`nova serve start --open`：用户把 `src/config.php` 的顶层 `port` 改成别的值后，浏览器仍打开 `127.0.0.1:10211`——服务在正确端口上跑着，页面却开错地方；同时 `nova version` 显示的版本永远落后于 `package.json`。

## 最终结论

**需要修改**

修正顺序：发现 12（端口键）→ 发现 1（版本分叉）→ 发现 14（`=== false`）→ 删死代码（6、7）→ 发现 13 待核实后对齐 Docker 端口。单行包装只删零调用的；`prompt` 转发有调用方，不动。

## 修复记录（2026-12-12，审计同日）

按报告顺序已落地：

1. 版本分叉：`build.php` 构建时以 `package.json` 为事实源同步 `src/config.php`（发现 1）。
2. `--open` 端口：新增 `BaseCommand::resolvePort()`，顶层 `port` 优先；`ServeCommand`/`DockerCommand`/`BuildCommand` 统一使用（发现 12、13，Dockerfile/compose 端口改为随项目 config 动态生成）。
3. `=== false` 判定统一：`GitCommand`、`UpdateCommand`（发现 14）。
4. 死代码删除：`Output::write/badge/box`、`liveLog*` 整块（发现 6、7）。
5. `BuildCommand` 构造器补 package.json 存在性与 JSON 校验（发现 15）。
6. `ltrim($path, './')` → `preg_replace('#^\./#', ...)`（发现 16）。
7. `getcwd()` → `workingDir`：PluginManager、UiManager 共 4 处（发现 17）。
8. CI：`php-version` 8.2 → 8.3；matrix 改为按 OS runner 跑 `php build.php --binary`（发现 18）。
9. `ConsoleColor::apply` 不可达分支删除；`Output::apply` catch 收窄为 `InvalidStyleException`（发现 9、10）。
10. `TestCase` Reflection 实例化 → 直接 `new`（发现 20）。

新功能：

- `plugin remove` 不再连带删除 require/ui_require 装出来的模块（只回滚自身 config）。
- `plugin add` 级联安装 `ui_require` UI 组件（原有能力，已端到端验证）。
- `php build.php --binary`：下载/复用 `.cache/spc`，首次自动 `spc download + build --build-micro`，产出 `dist/nova-<platform>` 原生二进制；`start.php` 兼容 phpmicro 下 `$_SERVER['argv']`；新增 `nova help` 子命令。
- tinyphp 拆分为独立构件库 [NovaPHPOrg/tinyphp](https://github.com/NovaPHPOrg/tinyphp)（release v1.0.0）；`src/Tinyphp.php` 按「本地目录 → .cache 缓存 → GitHub Release 下载」三级解析；`src/win/tinyphp`、`nova.phar`、`dist/`、`.cache/` 移出版本控制。

验证：`php -l` 全过；phar 重建后 `version/help/plugin list` 正常；二进制 `dist/nova-macos-arm64` 可运行；临时项目实测 `init → plugin add task（级联 captcha）→ plugin remove task（captcha 保留）→ docker（EXPOSE 10211）→ serve status` 全链路通过。
