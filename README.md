# GEOVis

<p align="center">
  <strong>面向品牌的 AI 可见度监测工具，支持 GPT、豆包和 DeepSeek。</strong><br>
  输入品牌和官网，生成可审核的提示词库，采集真实回答，并在一个仪表盘中查看品牌提及、引用、排名、来源、差距和竞争对手。
</p>

<p align="center">
  <a href="README.en.md">English</a> ·
  <a href="collectors/README.md">采集器说明</a> ·
  <a href="PROVENANCE.md">代码来源</a>
</p>

> GEOVis V1.0 是一个自托管、单租户的本地应用，适合个人和小团队评估使用，不是托管式 SaaS 服务。

## 快速开始

通常只需要以下几步：

1. 启动 Docker 服务。
2. 打开 `http://localhost:18081`，注册账号并创建品牌。
3. 检查网站提取出的词条和生成的提示词，然后启用提示词库。
4. 立即运行一批采集，或在 Overview 页面创建计划任务。
5. 在 AI Answers、Sources、Gaps、Competitors、Prompts 和 Reports 中查看结果。

配置 API 密钥后即可使用 GPT、DeepSeek 和豆包 Ark API。豆包网页版采集是可选功能，需要主机 Agent、可见的 Chrome 窗口以及已登录的 Chrome 配置文件；它与豆包 Ark API 是两个独立的采集渠道。

## V1.0 功能

| 模块 | 支持内容 |
| --- | --- |
| 品牌设置 | 添加多个品牌，审核官网提取的词条和主题，编辑提示词库，并在各分析页面切换品牌 |
| 提示词研究 | 默认生成少于 20 条 GEO 导向提示词，可编辑、导入、删除，选择层级并设置重复采样次数 |
| 采集任务 | 立即运行，或创建带固定提示词库版本和时区的每日/每周计划任务 |
| AI 助手 | GPT、DeepSeek、豆包 Ark API；也可通过主机 Agent 采集豆包网页版 |
| 分析 | 提及率、引用份额、首次提及位置、来源构成、差距、明确推荐排名和 GEOVis visibility v1 分数 |
| 竞争对手 | 从回答中匹配已知品牌并发现建议品牌，可接受、移除或重新跟踪 |
| 导出 | 下载 CSV/JSON，或调用 REST API v1 |

## Docker 快速启动

依赖：Git、Docker Compose v2、Node.js/npm。如果 WSL 或 Linux 中已有 Docker Engine，则不需要安装 Docker Desktop。

```bash
cp .env.example .env
docker compose build
docker compose run --rm --no-deps app composer install
npm ci
npm run build
docker compose run --rm --no-deps app php artisan key:generate
docker compose up -d postgres redis
docker compose run --rm app php artisan migrate --force
docker compose up -d
```

打开 [http://localhost:18081](http://localhost:18081)，注册用户并接入第一个品牌。想先查看演示数据时，可以运行：

```bash
docker compose exec app php artisan db:seed --class=AnalysisFixtureSeeder
```

演示数据会创建 `Lumina Air`（12 条提示词、72 次运行、381 条引用、154 次提及）。停止服务：

```bash
docker compose down
```

默认情况下数据库和 Redis 数据卷会保留。只有确定要删除本地数据时才使用 `docker compose down -v`。

### 一键启动与 WSL

如果还要使用豆包网页版采集，可以从仓库根目录启动应用和主机 Agent：

```bash
bash launchers/geovis-start.sh
```

如果 Docker 服务已经运行，只启动 Agent：

```bash
bash launchers/geovis-start.sh --agent-only
```

WSL 部署时，Docker、Python 和 Playwright 都放在 WSL 中，Windows 只提供已有的可见 Chrome。Windows 不需要再安装一套 Python 或 Docker。CDP 桥接和默认配置文件位置见 [collectors/AGENT.md](collectors/AGENT.md)。

## 配置 AI 服务

复制 `.env.example` 为 `.env`，只填写需要使用的服务：

```dotenv
OPENAI_API_KEY=
DEEPSEEK_API_KEY=
DOUBAO_ARK_API_KEY=
```

没有密钥时，该服务不能产生实时回答。GEOVis 会记录清晰的错误，不会伪造实时结果。修改 `.env` 后重建应用和队列容器：

```bash
docker compose up -d --force-recreate app queue
```

豆包网页版不使用 `DOUBAO_ARK_API_KEY`。请进入 **Accounts**，连接账号并在打开的浏览器窗口中登录，然后从该页面启动网页版采集。完整测试流程见 [collectors/LOCAL_TEST.md](collectors/LOCAL_TEST.md)。

## 仪表盘页面

- **Overview**：可见度、排名、助手对比、立即运行和计划任务。
- **AI Answers**：完整回答、检测到的品牌、引用和推荐证据。
- **Sources**：引用域名、来源构成、引用份额和 AI DA。
- **Gaps**：丢失回答、主题差距、来源差距，以及推荐但从未引用的竞争对手。
- **Competitors**：已跟踪品牌和从回答中发现的建议品牌。
- **Prompts**：每条提示词的运行、提及和引用表现。
- **Reports**：计划报告以及 CSV/JSON 导出。
- **Accounts**：API 账号状态和可选的豆包网页版 Agent 连接。

所有指标都限定在当前选中的品牌，并按助手分别展示，不会悄悄混合。分析页面共用同一个品牌选择器。

## 常见问题排查

```bash
docker compose ps
docker compose logs --tail=100 app queue scheduler
curl http://127.0.0.1:18900/health   # 可选：主机 Agent
```

- **Laravel 500 或数据库错误**：等待 Postgres 健康检查通过，再重新运行迁移命令。
- **仪表盘 API 返回 401**：使用与 `APP_URL` 相同的主机和端口，或把实际访问地址加入 `SANCTUM_STATEFUL_DOMAINS`。
- **Agent 显示 Offline**：运行启动脚本，确认 Python 可以导入 Playwright，并检查 `storage/logs/geovis-agent.err.log`。
- **Chrome/CDP 错误**：只关闭 GEOVis 使用的配置文件窗口，普通 Chrome 窗口可以保留，然后回到 Accounts 重新连接。不要修改 Windows 代理或全局端口转发设置。

完整采集流程和恢复说明见 [collectors/LOCAL_TEST.md](collectors/LOCAL_TEST.md)；分数定义见 [docs/composite-score-weights.md](docs/composite-score-weights.md)。

## 工作流程

1. **输入品牌与官网。** 创建品牌并填写网站地址。品牌监测建议使用品牌名，例如 `米家`；`米家空气净化器6 Pro` 是更窄的产品实体，会限制匹配范围。
2. **理解品牌。** GEOVis 获取官网信息，提取品牌域名、名称和别名、产品线及主题种子，由用户审核和修正。
3. **生成提示词。** 依次进行主题扩展、意图扩展、实体与竞品注入、需求塑形，以及去重、审核和版本管理。默认中英配置初始生成 18 条提示词：8 条品类发现、4 条比较、4 条购买场景、2 条品牌排名。审核或导入后的词库最多支持 400 条。Core 优先选择自然推荐类问题；主题应描述产品类别，而不是具体品牌型号。
4. **采集回答。** Run now 立即启动一批采集。Core 使用带核心标签的提示词，All 使用所选词库中的全部提示词。Answers per prompt 表示这一批内每条提示词的独立采样次数，不代表运行频率。完整回答和引用会按次保存。
5. **分析表现。** 按助手展示提及率、引用份额、Share of Model、首次提及位置、来源构成、Citation Rate、AI DA、Query Fanout、引用持续性和差距分析，以及 GEOVis visibility v1 和明确推荐排名。支持按全部运行和按天汇总，并提供样本量 `n`。情感分数仍在开发中。
6. **发现竞争对手。** 支持手动配置以及从已采集回答中发现建议品牌。建议列表按最近 30 天提及量排序；用户接受建议后才会进入跟踪列表。

API 和豆包网页版回答保存后，会匹配已知品牌并将未知品牌发现任务加入队列。如果回答来自已配置的 GPT 或 DeepSeek，会优先使用同一服务，否则使用可用的 OpenAI 或 DeepSeek 密钥。发现过程会产生额外的付费文本提取调用，不执行网络搜索；仅保留回答中实际出现的名称，并排除目标品牌及其别名。发现完成后会刷新建议；接受或手动添加竞品时，会重新匹配已保存的回答，不需要再次调用 API。

Competitors 页面显示分析进度，并提供 Analyze saved answers / retry discovery，用于旧回答或失败任务。单条回答详情显示提取错误。目标品牌的别名归入规范品牌名，每条回答仅计算一次，并使用最早的匹配位置。

### 立即运行与计划任务

计划采集需要用户自行创建，不会预装采集计划。每条计划绑定品牌、提示词库版本、API 助手、Core/All 范围、采样次数、每日或每周时间和时区。可以在 Overview 创建、暂停、恢复和删除计划。新词库版本不会自动替换已绑定的版本。

Docker 中的 scheduler 每分钟执行 `geovis:run-schedules` 检查计划。请保持 app、queue 和 scheduler 运行；停机后到期的计划只补发一次，不会重放所有错过的时段。恢复计划时使用下一个未来时间点。缺少密钥或处于 fixture 模式时，计划会记录错误，不会生成演示回答。计划状态反映派发情况，实际回答完成情况请在 AI Answers 查看。

豆包网页版采集从 Accounts 通过本地 Agent 和浏览器发起，不属于 API 计划任务。报告生成计划和每日滚动更新的竞品建议计数仍然启用。

## AI 助手与采集渠道

| 助手 | 渠道 | 说明 |
| --- | --- | --- |
| GPT | OpenAI Responses API + 网络搜索 | 实时采集需要 API 密钥 |
| 豆包 | 豆包 Ark API | 与可选的 doubao.com 网页采集器相互独立 |
| DeepSeek | DeepSeek Responses API + `deepseek_web_search` | 默认模型为 `deepseek-flash` |

实时采集需要相应的 `OPENAI_API_KEY`、`DEEPSEEK_API_KEY` 或 `DOUBAO_ARK_API_KEY`。Fixture 模式用于演示或测试，不能作为真实监测结果；实时模式缺少密钥时会明确报错。

## 技术栈与部署补充

Laravel 12、PHP 8.3+（Docker 使用 8.4）、Postgres 16、Redis、Vite 7、Blade 和 Tailwind。V1.0 每个部署实例为单租户，数据以 Brand 为根范围。

Docker Compose 会把仓库绑定挂载到容器，因此即使镜像中安装了 PHP 依赖，也需要按前面的快速启动步骤在挂载目录安装依赖。应用使用 `artisan serve --no-reload` 保留 Compose 的 `DB_HOST=postgres` 和 `REDIS_HOST=redis`；`.env` 中的回环地址用于原生运行。修改 `.env` 后请重新创建 app 和 queue。队列进程达到配置的任务数或运行时间限制后会自动重启。

默认地址为 `http://localhost:18081`。修改端口时，设置 `APP_PORT`，同时更新 `.env` 中的 `APP_URL`。原生部署需要 PHP 8.3+、Postgres 和 Redis，然后执行：

```bash
composer install
npm install && npm run build
php artisan migrate
php artisan serve
```

## 仪表盘与路由

仪表盘位于 `/dashboard`，采用 Blade、Tailwind 和 Breeze 会话认证。首次使用可在 `/register` 注册，再到 `/onboarding` 接入品牌，依次完成官网信息审核、提示词审核和词库启用。没有品牌时，仪表盘会跳转到引导流程。

| 路由 | 内容 |
| --- | --- |
| `GET /dashboard` | 按助手展示指标、可见度分数、明确排名、助手与市场矩阵、丢失回答数、竞品、立即运行和最近回答 |
| `GET /dashboard/brands/{brand}/answers` | AI 回答列表，支持助手、市场和提示词过滤 |
| `GET /dashboard/brands/{brand}/answers/{run}` | 完整回答、检测到的品牌、首次提及位置、明确推荐排名与证据、情感分数开发状态和引用 |
| `GET /dashboard/brands/{brand}/sources` | 引用来源、域名、类型、引用数、回答数、份额和来源构成 |
| `GET /dashboard/brands/{brand}/gaps` | 丢失回答、主题与来源差距，以及在回答中被推荐但从未引用其自有域名的已跟踪竞品 |
| `GET /dashboard/brands/{brand}/competitors` | 跟踪和建议竞品；接受、移除、重新跟踪和手动添加 |
| `GET /dashboard/brands/{brand}/reports` | 最近的周报/月报、历史报告和 CSV/JSON 导出 |
| `GET /dashboard/brands/{brand}/prompts` | 每条提示词的运行、提及和引用统计 |
| `POST /dashboard/brands/{brand}/probe` | 为启用的提示词库派发采集任务 |

指标按助手分别展示，并标明样本量 `n`。可从指标进入对应运行记录。市场过滤和助手切换通过会话 Cookie 调用同一套 REST API；导出按钮使用 API 导出接口。

Overview、AI Answers、Sources、Gaps、Competitors、Prompts 和 Reports 共用品牌选择器，切换后保持当前面板。选择保存在浏览器会话中，经过 Accounts 和导航链接时仍会保留；Accounts 的采集也默认使用该品牌。切换品牌会清除回答、提示词和报告详情 ID，同时保留助手、渠道和市场过滤。

指标、Sources、Gaps 和新生成报告仅使用所选品牌词库的回答。已删除的会话品牌会回退到第一个剩余品牌；显式请求不存在的品牌仍返回 404。演示数据加载后可直接进入 `/dashboard` 查看。

## 可见度分数与推荐排名

`geovis-visibility-v1` 是 GEOVis 自定义的综合分数，不是 GEOly 的 AIGVR，也不代表推荐概率：

```text
score = 100 * (0.50 * mention_rate + 0.25 * prominence + 0.25 * own_domain_citation_rate)
```

三个分量使用同一组合格回答。每条回答最多计算一次品牌提及和一次自有域名引用。突出程度 `prominence` 为 `1 - 首次提及字符偏移 / 回答字符长度`，限制在 0 到 1；未提及品牌时记为 0，再对全部合格回答求平均。推荐排名独立报告，不会因某条回答没有有序推荐而改变分数公式。情感分数和从引用页面补充抓取的元数据不参与计算。

空回答、明确标记的 demo/fixture 结果和已知引用采集不完整的回答不参与分数。网页回答需要 `reference_summary.source_metric_eligible=true`；API 回答使用服务返回的引用列表。显式配置的品牌域名优先于品牌官网域名，自有域名及其子域名均可匹配。缺少品牌域名或没有合格样本时，分数为 null，不会显示为 0 或重新分配权重。

API 返回分数版本、权重、各分量、状态、合格样本量 `n` 和排除数量。其他指标保留原有采样规则，数值可能不同于综合分数的筛选后分量。比较分数时，请保持词库、市场、采集渠道和引用覆盖范围一致。

排名提取采用保守的规则方法 `explicit_order_v1`：识别明确数字排名、包含排名列的表格，或在问题/回答中有排名语境的连续编号推荐列表。普通编号选项、无序列表和出现顺序不构成推荐排名。不支持的格式保持未排名；品牌位置存在冲突时，不计入排名汇总。单条回答详情提供支持该排名的文本。

平均排名仅使用目标品牌有明确且无歧义排名的回答，数值越小越好。首位率的分母是所有存在明确排名的回答，包括未出现目标品牌的排名，并非全部回答。排名提取不需要抓取来源页面，也不使用语义情感分类器。

`per_day` 模式会先计算每天有定义的分数、分量、平均排名和首位率，再按天等权平均；数量则按天相加。API 包含每日证据。CSV 导出包含 `visibility_score_v1`（0–100）、`mean_explicit_rank`（序数）和 `first_place_rate`（0–1），无可用数值时留空；JSON 包含计算方法。历史已保存报告不会自动重写。

## REST API v1

基础路径为 `/api/v1`，按品牌和助手划分，不混合不同助手的数据。

**认证：** 使用 Sanctum。程序客户端通过 `POST /api/v1/tokens` 提交邮箱和密码，获取只返回一次的 Bearer token，请自行保存；之后发送 `Authorization: Bearer <token>`。`DELETE /api/v1/tokens` 撤销当前请求使用的 token。未认证请求返回 401。仪表盘使用会话 Cookie；访问域名需要在 `.env.example` 所述的 `SANCTUM_STATEFUL_DOMAINS` 中。

**参数约束：** 要求 `assistant` 的接口在参数缺失或无效时返回 400。`base` 支持 `all_runs`（默认）和 `per_day`，其他值返回 400。被功能开关禁用的指标不会出现在 `/metrics` 中，而不是返回 0。可选的 `project` 参数会经过校验，但不选择品牌；品牌以 URL 中的 ID 为准。

| 方法 | 路径 | 说明 |
| --- | --- | --- |
| `POST` | `/api/v1/tokens` | 登录并获取 Bearer token，带频率限制 |
| `DELETE` | `/api/v1/tokens` | 撤销当前 token |
| `GET` | `/api/v1/brands` | 品牌列表及数量统计 |
| `GET` | `/api/v1/brands/{brand}` | 品牌、域名、别名和启用词库版本 |
| `GET` | `/api/v1/brands/{brand}/metrics?assistant=&base=&market=` | `computeAll()` 指标及 `n`；`market` 为 `all` 或两位国家代码，无国家信息的提示词只计入 `all` |
| `GET` | `/api/v1/brands/{brand}/gaps?assistant=` | 丢失回答、主题差距、来源差距和 `recommended_never_cited`；功能关闭时返回 404 |
| `GET` | `/api/v1/brands/{brand}/sources?assistant=&market=` | 来源构成、AI DA 和引用来源统计 |
| `GET` | `/api/v1/brands/{brand}/prompts` | 按助手统计每条提示词的运行、品牌提及和自有域名引用 |
| `GET` | `/api/v1/brands/{brand}/runs?assistant=&prompt_id=` | 分页运行记录；`limit`/`offset` 有范围限制；`prompt_id` 支持 UUID 或行 ID |
| `GET` | `/api/v1/brands/{brand}/answers/{run}` | 按运行 UUID 获取完整回答、引用和提及 |
| `GET` | `/api/v1/brands/{brand}/topics` | 主题和提示词数量 |
| `GET` | `/api/v1/brands/{brand}/competitors?status=` | 已跟踪、建议和移除的竞品（`tracked`/`suggested`/`removed`） |
| `POST` | `/api/v1/brands/{brand}/competitors` | 手动添加 `name`、`domains[]` 和 `aliases[]`；同名建议或已移除竞品会重新跟踪，不创建重复记录 |
| `POST` | `/api/v1/brands/{brand}/competitors/{competitor}/accept` | 将建议或已移除竞品设为跟踪，保留记录、历史和名称写法 |
| `POST` | `/api/v1/brands/{brand}/competitors/{competitor}/remove` | 将竞品设为已移除；可通过 accept 恢复 |
| `GET` | `/api/v1/brands/{brand}/reports` | 周报/月报列表，按新到旧排序 |
| `GET` | `/api/v1/brands/{brand}/reports/{report}` | 报告及完整数据 |
| `GET` | `/api/v1/brands/{brand}/reports/{report}/export?format=csv\|json` | 导出报告；CSV 为展平后的相同内容 |
| `GET` | `/api/v1/brands/{brand}/export?format=csv\|json&assistant=&base=&market=` | 指标和运行导出；CSV 与 JSON 包含相同的数据行 |
| `POST` | `/api/v1/brands/{brand}/probe` | 派发采集任务，返回 202；必须指定 `assistant`；`prompt_ids` 可选，否则使用启用词库的 `tier`（默认 `core`）；`repeats` 为 1–10，默认 3 |

市场过滤后的指标中，`n_runs` 仍表示该品牌和助手的总运行数（`Sample::allRuns()` 不应用提示词的市场过滤），`n_answers` 和 `n_prompts` 则限定在所选市场。所有运行数都受品牌范围约束。Gaps 只支持合并分析，传入非 `all` 市场会返回 400。豆包 API 采集使用 Ark；网页采集通过 Accounts 和本地 Agent 运行。

## 开发与测试

```bash
vendor/bin/phpunit            # 完整测试集，使用 SQLite 内存数据库
vendor/bin/pint --test        # 代码风格检查
```

原有指标与 Python 参考原型进行一致性测试，相同演示数据要求最大数值差为 0.0。新增的可见度分数、排名指标和情感开发状态有独立测试，不纳入旧指标一致性比较。测试见 `tests/Feature/GeoVis/Analysis/MetricsParityTest.php`。
