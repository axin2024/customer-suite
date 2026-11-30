# 客户成功与续约

## 从合同到续约

1. 本公司经理打开「客户成功」，给有效合同分配客户成功岗位的成员。
2. 负责人采集健康度。每份快照保留原始客户版本、当期合同版本、未解决的服务和交付计数、扣分理由、采集人及 UTC 时间。负责人交接后，现任人员可查阅历史。
3. 经理在「续约工作台」扫描到期窗口。系统以签约公司、合同和有效版本的到期日为键，生成一份续约记录和一条销售商机。重复请求和并行扫描共用这个约束。签署补充协议并改变到期日后，扫描生成新周期，并结束旧的开放周期。到期日相同的修订保留既有周期。
4. 客户成功负责人安排跟进，选择续约成功或者记录流失分类与原因。成功时登记签署凭据编号。续约和商机阶段在同一事务更新，商机保留阶段历史。新合同仍按签约流程归档。
5. 发送续约提醒时，选择联系人、渠道与内容。触达工作单保留操作者、状态、拦截原因、尝试次数与渠道回执。入队和处理时都检查合同周期、客户状态及联系人同意。

模型 v1 从 100 分扣减。冻结扣 100 分。已终止或已到期扣 45 分，30 天内到期扣 15 分。每份未解决工单扣 3 分，其中已升级额外扣 10 分，服务扣分合计最多 35 分。每项未解决交付问题扣 5 分，合计最多 25 分。80 分及以上为「健康」，60–79 分为「需关注」，其余为「有风险」。客户冻结后，合同工作台立即显示风险与暂停状态，原快照仍可按历史版本查询。

## 定时处理

按公司为下列 CLI 命令设置定时器。使用拥有该公司经理权限的服务账号编号。处理进度可以从「续约工作台」及操作回执查询。

```sh
docker compose exec -T web php bin/crm.php renewal-scan <公司编号> <经理编号> 30
docker compose exec -T web php bin/crm.php outreach-due <公司编号> <经理编号>
```

每次扫描处理最多 50 份候选合同，返回 `more` 供调度器判断是否继续。触达每批最多处理 20 条待办。渠道结果不确定时按分钟退避，间隔从 1 分钟逐步加长到 256 分钟。客户冻结、撤回同意或联系人变更时，工作单显示已拦截，等待负责人复核。解除冻结后，负责人可重试原工作单。联系方式或联系人版本变化时，核对同意后新建工作单。

## 嵌入渠道网关

默认配置 `CRM_OUTREACH_MODE=replay`。工作单显示「回放完成」并附带合成回执。需要真实渠道时，在部署端配置 `CRM_OUTREACH_MODE=webhook`、`CRM_OUTREACH_WEBHOOK` 和 `CRM_OUTREACH_SECRET`。地址为受信任的 HTTPS 接收端，密钥至少 32 字节，由部署方保存。工作单在入队时绑定回放或 webhook 模式。

请求使用 `POST`，正文是带 `idempotency_key`、`channel`、`address`、`message` 的 JSON。渠道同意允许时才读取并向网关提交当前地址。工作单和操作回执无需存储地址。

- `Idempotency-Key` 与正文的 `idempotency_key` 相同。
- `X-CRM-Timestamp` 为 UTC Unix 秒。网关应检查时间窗口，并校验 `X-CRM-Signature` 中 `sha256=` 后的十六进制值。签名输入为「时间戳、小数点、原始正文字节」，算法为 HMAC-SHA256。
- 网关应以幂等键持久化接收结果，并在重试时返回同一回执。接收成功返回 HTTP 2xx 及 JSON，如 `{"idempotency_key":"原始幂等键","reference":"gateway-001"}`。CRM 记录的是渠道接收回执。网关负责后续实际发送和投递跟踪。
- HTTPS 失败、非 2xx、错误的幂等键以及不完整的回执会进入待重试。渠道处理中断后，用原幂等键向同一部署网关查询或重试。

## 测试

`tests/customer-success.php` 在隔离 MySQL 中验证 AC-13 和 AC-14，并覆盖改派、撤权、流失与续约结果、渠道回放和退避。`tests/outreach-gateway.php` 使用自行生成的临时 TLS 证书、本机接收端及合成地址，验证签名、匹配回执和不确定结果处理。HTTP 工作台测试检查岗位页面、健康度来源、表单与拦截说明。

## 订阅续约自动跟进

在 **订阅续约看板 → 自动续约跟进规则** 按公司和套餐配置规则。较小的优先级数字先匹配，同优先级按编码排序。草稿可预览两段等长、相邻的用量窗口、未结逾期账单和排除原因。用量窗口截至当月第一天，以订阅的计费时区计算，并要求覆盖期间的账单全部锁定。锁账前采集的事件进入窗口，零基线或缺失用量标为数据不足。财务锁账时可填到期日，默认锁账后 30 天。升级时既有锁定账单以历史 UTC 锁定日加 30 天补齐。

发布规则后，可在看板扫描，也可定期运行以下命令。大批量扫描按返回的 next_after 继续，下一轮从头开始；触达执行每批最多处理 30 个到期步骤。

    php bin/crm.php followup-scan <公司编号> <经理编号> [上一页游标]
    php bin/crm.php followup-due <公司编号> <经理编号>

序列保存启动规则版本、证据和案件预测。邮件按规则的收件时区进入可发时段。客户经理从续约案件暂停、恢复、接管或关闭序列，并查看到期任务、渠道回执和回复。案件记录关联已签合同版本及实际金额。看板的跟进汇总按案件去重，只计入有签署前触达的已续约案件。

邮件中继接收 CRM_RENEWAL_MAIL_URL 的 HTTPS POST，配置 CRM_RENEWAL_MAIL_SECRET 后验证 X-CRM-Timestamp 和 X-CRM-Signature。签名形式为 sha256= 加 HMAC-SHA256 十六进制摘要，签名原文为时间戳、一个点和原始 JSON 字节。Idempotency-Key 头和正文 idempotency_key 相同。

| action | 正文字段 | 渠道回执 |
| --- | --- | --- |
| send | idempotency_key、channel、address、subject、message | 同一 idempotency_key，state 为 accepted，附 reference |
| lookup | idempotency_key | 回读原 accepted 回执；渠道确定原请求未被接受时返回 not_accepted |

中继应按 idempotency_key 去重，并保留可供查单的原回执。超时或无法确认时，序列展示待渠道查单，并保留同一个键。查单确认未接收后再次排程。待配置时保留未发步骤。

中继向 POST /renewal-followups/mail-reply 发送 type 为 message.replied 的 JSON。该请求用单独的 CRM_RENEWAL_REPLY_SECRET 和相同签名方式，签名时间戳有效期为 5 分钟。正文包含 event_id、idempotency_key、reference、from 和带时区的 occurred_at。已有频道回执和实际收件人用于验证回复归属。系统记录事件及时间，保护联系人地址及邮件正文。客户回复撤销未发步骤并产生单一接管待办。

运行 php tests/renewal-followups.php 核对 CRM-01 至 CRM-06。php tests/outreach-gateway.php 使用本地 HTTPS 接收端核对签名、响应丢失及原键查单。浏览器验收先设置 CRM_TEST_RENEWAL_BROWSER_FIXTURE 为临时文件并运行续约测试，再对同一个测试数据库启动 PHP 服务，设置 CRM_TEST_URL 后运行 python tests/renewal-followup-browser.py <样例文件> <证据目录>。回复接口的测试实例使用本地测试密钥配置 CRM_RENEWAL_REPLY_SECRET。
