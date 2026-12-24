# Conflux API Payment for Magento 2

## 1.0.5 支付结果与退款

- Direct 和 Hosted 都回到插件的支付状态页。结账会话中的订单、店铺和返回引用必须一致。成功页要求已有匹配的收款和已付发票。验证未决、查单过早或超时时，请完成原验证并点击查询支付状态，勿重复付款。
- 为两个支付方式开通查单、交易列表和 `/api/v1/refund/query` 权限。将支付和退款通知都指向本站 HTTPS 的 `/conflux/notify/index/`。在 Conflux 退款时保留此通知地址。插件不会主动向网关发起退款。
- 已验签的成功退款与原付款、退款查询相符后，按平台退款流水号登记 Magento 离线贷项。部分退款只作金额调整，不假定退回的商品。累计全退时处理剩余商品数量并抵扣先前调整。商品、税额和库存分配请按实际退货复核。已有手工贷项、重建单、金额或汇率无法准确匹配、未记收款等情况需人工复核，不重复退款。
- 启用 Magento 默认 cron 组。每 5 分钟按启用的店铺和支付方式补查最近 7 天申请的退款，每轮每配置 50 条，续查下一页。上线前先核对这段时间的历史退款。漏通知超出窗口、停用的支付方式及异常订单请另行对账。关注日志中的 `Review Conflux refund`、`refund scan deferred` 与回调非 200 响应。

[English](README.md)

Conflux API Payment for Magento 2 为 Magento 结账流程提供两种支付方式：

- **Conflux 信用卡支付** (`conflux_direct`)
- **Conflux 托管收银台** (`conflux_checkout`)

该模块会根据 Magento 订单创建 Conflux 支付请求，在需要时跳转客户到支付页面，并处理 Conflux 支付通知以更新 Magento 订单状态。

## 直连支付升级与对账

- 升级时暂停结账，执行 `setup:upgrade`，并同步部署前端静态资源和清理缓存。旧版打开的页面需要刷新。数据补丁分批删除购物车和订单支付 JSON 中旧版的卡号、CVV 和有效期字段，保留脱敏卡号。清理不可逆，备份、外部系统和日志须单独核查。遇到含旧字段的无效 JSON 时先人工复核再重新执行升级。
- Direct 需要同源 HTTPS。浏览器下单只提交卡种、尾号、尝试标识和设备信息。下单后单独向 `conflux/direct/start` POST 表单，包含 Magento form key、尝试标识和卡信息。自定义前端须同步适配。卡信息仍经商户服务器转发，须禁用代理、APM 和应用层的请求体记录。设备时区保留分钟。
- Direct 和 Hosted 发起前均先持久化尝试标记。网关结果不明时重复请求只查单。不要手工清除标记重扣。请先核对商户订单号和交易流水。
- 两种支付方式的商户凭据均需有 `/api/v1/query` 和 `/api/v1/transaction/list` 权限。自动入账、过期检查及成功通知均检查退款、询单、拒付和预警。已明确失败的退款不阻止入账。历史不完整或不可用时暂停入账，检查日志后复核。交易历史按时间窗口分页，每次核验至少增加三次请求。请在上线前验证网关限流和回调超时。

## 环境要求

- PHP `^8.1`
- Magento framework `^103.0`
- Magento 2 模块：
  - `Magento_Backend`
  - `Magento_Checkout`
  - `Magento_Config`
  - `Magento_Directory`
  - `Magento_Payment`
  - `Magento_Sales`
  - `Magento_Store`

## 安装

使用 Composer 安装模块：

```bash
composer require confluxapi/magento2-payment
bin/magento module:enable Conflux_Payment
bin/magento setup:upgrade
bin/magento cache:flush
```

如果 Magento 运行在生产模式，还需要执行：

```bash
bin/magento setup:di:compile
bin/magento setup:static-content:deploy
```

## 升级

如果模块通过 Composer 安装，可以使用以下命令升级：

```bash
composer update confluxapi/magento2-payment
bin/magento setup:upgrade
bin/magento cache:flush
```

如果需要升级到指定版本，例如 `1.0.1`：

```bash
composer require confluxapi/magento2-payment:1.0.1
bin/magento setup:upgrade
bin/magento cache:flush
```

如果 Magento 运行在生产模式，还需要执行：

```bash
bin/magento setup:di:compile
bin/magento setup:static-content:deploy -f
```

如果模块是手动安装在 `app/code/Conflux/Payment` 目录下，先用新版本文件替换该目录内容，然后执行：

```bash
bin/magento setup:upgrade
bin/magento cache:flush
```

## 手动安装

如果包暂未发布到 Packagist，可以将模块放到以下目录：

```text
app/code/Conflux/Payment
```

然后启用模块：

```bash
bin/magento module:enable Conflux_Payment
bin/magento setup:upgrade
bin/magento cache:flush
```

## 卸载

如果只需要禁用模块，不删除安装包，执行：

```bash
bin/magento module:disable Conflux_Payment
bin/magento setup:upgrade
bin/magento cache:flush
```

如果模块通过 Composer 安装，并且需要完全移除，执行：

```bash
bin/magento module:disable Conflux_Payment
composer remove confluxapi/magento2-payment
bin/magento setup:upgrade
bin/magento cache:flush
```

如果 Magento 运行在生产模式，还需要执行：

```bash
bin/magento setup:di:compile
bin/magento setup:static-content:deploy -f
```

如果模块是手动安装的，先禁用模块，然后删除：

```text
app/code/Conflux/Payment
```

## 配置

在 Magento 后台进入：

```text
Stores > Configuration > Sales > Payment Methods
```

可以配置以下一个或两个支付方式。

### Conflux 信用卡支付

配置分组：

```text
Conflux Credit Card
```

支付方式代码：

```text
conflux_direct
```

可配置字段：

- **启用**：启用或禁用信用卡直连支付方式。
- **标题**：结账页展示的支付方式标题。
- **支付方式图标**：可选，多选预设支付方式图标，并显示在结账页支付方式标题旁，包含卡组织、钱包和本地支付方式。
- **新订单状态**：下单后的 Magento 初始订单状态。
- **API 基础地址**：Conflux 提供的完整 API 接口地址。
- **App ID**：Conflux API 应用 ID。
- **App Secret**：Conflux API 密钥，该值会由 Magento 加密保存。
- **商户号**：Conflux 商户号。
- **网关号**：Conflux 网关号。
- **适用国家**：允许全部国家或仅允许指定国家。
- **指定国家**：启用指定国家时的国家白名单。
- **最小订单金额**：该支付方式允许的最小订单金额。
- **最大订单金额**：该支付方式允许的最大订单金额。
- **排序**：结账页支付方式显示顺序。

### Conflux 托管收银台

配置分组：

```text
Conflux Hosted Checkout
```

支付方式代码：

```text
conflux_checkout
```

可配置字段：

- **启用**：启用或禁用托管收银台支付方式。
- **标题**：结账页展示的支付方式标题。
- **支付方式图标**：可选，多选预设支付方式图标，并显示在结账页支付方式标题旁，包含卡组织、钱包和本地支付方式。
- **新订单状态**：下单后的 Magento 初始订单状态。
- **API 基础地址**：Conflux 提供的完整 API 接口地址。
- **App ID**：Conflux API 应用 ID。
- **App Secret**：Conflux API 密钥，该值会由 Magento 加密保存。
- **商户号**：Conflux 商户号。
- **网关号**：Conflux 网关号。
- **收银台过期时间（秒）**：托管收银台过期时间。模块会限制该值在 `7200` 到 `86400` 秒之间。
- **适用国家**：允许全部国家或仅允许指定国家。
- **指定国家**：启用指定国家时的国家白名单。
- **最小订单金额**：该支付方式允许的最小订单金额。
- **最大订单金额**：该支付方式允许的最大订单金额。
- **排序**：结账页支付方式显示顺序。

## Conflux 回调地址

模块创建支付时会向 Conflux 传递以下 URL。

### 支付通知地址

```text
https://your-domain.com/conflux/notify/index
```

支付和退款通知均使用 POST 发送到该地址。

### 支付结果返回地址

```text
https://your-domain.com/conflux/checkout/status/ref/{order_id}/
```

Direct 和 Hosted 的正常返回以及新建 Hosted 会话的取消返回都使用此地址。插件依据原结账会话和服务器核验结果决定显示成功、失败或等待确认。请保留返回路径中的订单引用，不要将返回地址固定为成功页。

## 支付通知处理

控制器接收 `PAYMENT` 和 `REFUND`，从已签名的 `data_raw` 读取 `mch_order_no` 及交易信息。

- 对于核验通过的成功付款，插件登记收款并生成已付发票。同一 Flow 只入账一次。已取消订单收到迟到的成功通知时，后台会留下人工核对备注，不会自动恢复订单。
- 如果成功通知先于支付响应到达，待付款原单可能还没有 Flow。插件验签后，使用原店铺和付款方式按商户订单号查单。只有查询结果为 `SUCCESS`，且 Flow、订单号、金额、币种均与通知及订单相符时才入账。支付响应稍后到达时，插件在订单锁内重读订单，保留已入账的结果。
- 收到失败通知时，插件在取消前向 Conflux 查单。只有确认失败、没有收款冲突且 Magento 允许取消时才取消订单。
- JSON 无效、订单不存在、支付方式不匹配或签名无效时会返回错误 HTTP 响应。

## 定时查单补偿

请确保服务器正在运行 Magento Cron 的 `default` 组。可在 `cron_schedule` 中检查 `conflux_reconcile_payments` 的执行记录。任务每 5 分钟运行一次，轮询下单满 5 分钟、未满 24 小时的 Conflux 待支付订单。每轮最多检查 50 单，运行到 30 秒后不再开始下一单，剩余订单留到下一轮。

任务只调用查单接口，不会再次扣款。即使支付响应丢失、没有保存 Flow，任务也会按 Magento 订单号 `mch_order_no` 查单，保留前导零。只有 `SUCCESS` 且订单号、金额、币种、Flow 核验通过后才补记收款和开票。已有 Flow 必须匹配。缺失 Flow 时，插件在同一事务中记录查回的 Flow、一笔收款、一张已付发票和订单备注。过期取消前的成功查单也使用这套校验。

未确认成功的定时查单不会取消订单或刷新其过期时间。查单异常或数据冲突会记录警告。缺失 Flow 且存在跨店同号、已有交易、已有履约或关联重建单时需人工核对。定时任务不回扫满 24 小时的历史订单。

## 在后台确认重建单的 Conflux 付款

仅对原单已取消、双方仍保留 Magento 重建关联、重建单待付款且两单都没有入账或发货记录的情况使用。两单必须属于同一店铺，订单金额、基础金额及对应币种必须一致。插件不根据订单号后缀推断关联。

1. 为经授权的操作员授予订单查看权限及订单操作下的 **Confirm Conflux Payment on Rebuilt Orders** 权限。权限变更后重新登录。
2. 打开 **Sales → Orders → 重建单 → Payment Information**，核对原单的 Conflux Flow，点击 **Verify Conflux Payment**。原单没有保存 Flow 时，可从 Conflux 后台查找原始流水并输入。
3. 核对原单号、重建单号、Flow、金额及币种。若重建单用的是 Square，先到 Square 后台确认没有付款、授权或在途交易，核实后才能勾选。插件不访问 Square。无法确认时停止操作。
4. 在五分钟内点击 **Confirm Conflux Payment**。插件重新查询原单和交易历史，核对成功后才会在重建单登记收款。一个管理员会话只保留最近一次核验，确认后凭证失效。

插件使用原单的 Conflux 配置查询流水，自原单创建时起分段分页检查退款、询单、拒付和拒付预警。已确认失败的退款不阻止入账。发现其他退款、风险记录、历史查询不完整或超时，均需人工复核。已有支付尝试、关联不完整、有其他重建单或有发票的订单也需单独处理。

成功后，原单保留取消状态，重建单沿用原单的 Conflux 支付方式，并记录原支付方式和操作员。核对一张已付发票、一笔对应 Flow 的收款、已付全额及零待付金额。插件不会再次扣款或主动发货。请另查马帮接收记录，确认订单已同步。

## 测试

建议先使用 sandbox API 基础地址测试。

推荐测试流程：

1. 在 Magento 后台启用一个支付方式。
2. 配置 `API Base URL`、`App ID`、`App Secret`、`Merchant Number` 和 `Gateway Number`。
3. 清理 Magento 缓存。
4. 在前台使用已启用的 Conflux 支付方式下单。
5. 确认客户跳转或支付发起流程正常。
6. 触发 Conflux 支付通知。
7. 确认支付成功后 Magento 订单进入 `processing` 状态。

常用 Magento 命令：

```bash
bin/magento module:status Conflux_Payment
bin/magento cache:flush
bin/magento setup:upgrade
```

## 故障排查

### 结账页不显示支付方式

检查：

- 支付方式已在 Magento 后台启用。
- Magento 缓存已清理。
- 订单国家符合支付方式的国家限制。
- 订单金额在配置的最小和最大金额范围内。

### API 凭证错误

确认当前支付方式已配置以下字段：

- App ID
- App Secret
- Merchant Number / 商户号
- Gateway Number / 网关号

同时确认配置的 API 基础地址与凭证匹配：

- Sandbox API 基础地址
- Production API 基础地址

### 支付通知未更新订单

检查：

- Conflux 可以访问 `https://your-domain.com/conflux/notify/index`。
- 通知请求使用 `POST` 方法。
- `data.mch_order_no` 与 Magento 订单增量编号一致。
- 订单支付方式为 `conflux_direct` 或 `conflux_checkout`。
- 通知签名使用匹配的 App Secret 生成。

## 包名

```text
confluxapi/magento2-payment
```

## 模块名

```text
Conflux_Payment
```

## 许可证

MIT
