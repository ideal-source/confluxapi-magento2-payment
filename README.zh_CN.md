# Conflux API Payment for Magento 2

[English](README.md)

Conflux API Payment for Magento 2 为 Magento 结账流程提供两种支付方式：

- **Conflux 信用卡支付** (`conflux_direct`)
- **Conflux 托管收银台** (`conflux_checkout`)

该模块会根据 Magento 订单创建 Conflux 支付请求，在需要时跳转客户到支付页面，并处理 Conflux 支付通知以更新 Magento 订单状态。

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

Conflux 应使用 `POST` 方法向该地址发送支付通知。

### 托管收银台取消地址

```text
https://your-domain.com/conflux/checkout/cancel
```

客户在托管收银台取消支付后会返回该地址。

### 支付成功返回地址

```text
https://your-domain.com/checkout/onepage/success
```

支付流程完成后，客户会返回 Magento 标准结账成功页面。

## 支付通知处理

通知控制器接收 Conflux 的 `PAYMENT` 类型通知。

模块会从以下字段读取 Magento 订单增量编号：

```text
data.mch_order_no
```

通知处理行为：

- 对于核验通过的成功付款，插件登记收款并生成已付发票。同一 Flow 只入账一次。已取消订单收到迟到的成功通知时，后台会留下人工核对备注，不会自动恢复订单。
- 收到失败通知时，插件在取消前向 Conflux 查单。只有确认失败、没有收款冲突且 Magento 允许取消时才取消订单。
- JSON 无效、订单不存在、支付方式不匹配或签名无效时会返回错误 HTTP 响应。

## 定时查单补偿

请确保服务器正在运行 Magento Cron 的 `default` 组。可在 `cron_schedule` 中检查 `conflux_reconcile_payments` 的执行记录。任务每 5 分钟运行一次，轮询下单满 5 分钟、未满 24 小时的 Conflux 待支付订单。每轮最多检查 50 单，运行到 30 秒后不再开始下一单，剩余订单留到下一轮。

任务只调用查单接口。核对原 Flow、订单号、金额及币种后，只有 `SUCCESS` 才补记收款和开票，不会再次扣款。其他结果不会提前取消订单或刷新订单的过期时间。查单异常或数据冲突会记录警告。已关联的重建单和历史积压订单需要另行核对。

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
