# Messagio PHP SDK (`msgmcp`)

[설치 안내 · Installation](../README.md)

Server-side SDK for PHP 8.1+ with `ext-curl` and `ext-json` only (no Guzzle, no runtime
Composer dependencies). It supports the generated API-key operations, CRM ingest, identity tokens and webhook verification.

Semantics match the other SDKs:

- Explicit public, P5 and CRM ingest origins. HTTPS, or HTTP only for `localhost`, `127.0.0.1`,
  `[::1]`. The workspace is bound once on the `Runtime`, never passed per call.
- Operations that declare it require a caller-supplied `Idempotency-Key`; a missing one is refused
  before anything is sent. Persist it before the call; after an ambiguous failure reconcile with
  the same key, never a new one.
- The customer email writes (`emails->send`, `batch`, `update`, `cancel`, `domains->create`,
  `suppressions->create`, `templates->create`, `createVersion`, `test`) take an optional
  `Idempotency-Key`, as Resend does: pass `$idempotencyKey` (1-256 visible ASCII) and it is sent
  verbatim; omit it and the runtime generates a UUID v4 for that call. Either way every attempt
  repeats the key, and a failure reports the key it carried as
  `$error->idempotencyKey()`. After an ambiguous failure (network, timeout, 5xx) call again with
  that key, or supply your own key up front, so a repeat never sends twice. Message sends (SMS,
  알림톡, RCS) still require a caller-supplied key.

  ```php
  try {
      $sent = $api->emails->send($email);            // a UUID v4 key is generated for this call
  } catch (Msgmcp\MsgmcpException $error) {
      $key = $error->idempotencyKey();               // reconcile with: $api->emails->send($email, $key)
  }
  ```
- Safe retries (see Retries) and no redirects (a 3xx is a protocol failure, code `redirect`).
  `delivery_unknown` is a message state, not a retry signal.
- Answers are bounded per operation (`x-msgmcp-max-response-bytes`, else 4 MiB for JSON and
  8 MiB for files), never compressed, strictly parsed (valid UTF-8, no duplicate members, bounded
  depth, 64 unless the operation states one, and token count) and decoded into typed models.
- Path values are percent-encoded per segment (every byte outside `A-Z a-z 0-9 - . _ ~`); `.` and
  `..` are refused. Request bodies are canonical JSON (no members differing only by case).
- A 202 `post_approval_pending` answer is a typed `PostApprovalPendingException`, never a result.
- Errors never carry the API key, URLs, request data or upstream text.

## Retries

Retries are on by default and apply only to calls that are safe to repeat. The contract's
`x-msgmcp-retry` on each operation decides, so the SDK never works it out from the method or the
key:

| Call | Class | On a 429, a 5xx or a network failure |
|---|---|---|
| `GET` | `safe` | retried |
| `POST` whose `Idempotency-Key` the server deduplicates | `keyed` | retried with the same key and body bytes |
| any other `POST`, `PUT`, `PATCH`, `DELETE` | `never` | one attempt, whatever the settings say |

- Two retries by default (three attempts), 0-5 allowed. The wait before retry n is uniformly random
  in `[base/2, base]` with `base = min(8 s, 500 ms x 2^(n-1))`.
- `Retry-After` in delta-seconds raises the wait. A wait above 30 s, or past the deadline, is not
  taken: the failure returns at once with its Retry-After. An HTTP-date is ignored.
- A retried call has a total deadline from its first attempt: 60 s by default, 90 s at most. Each
  attempt gets at most what remains. With zero retries the deadline does not apply, so a single
  attempt longer than 90 s needs zero retries.
- A P1 guidance of `retryable: false` stops the retries; `retryable: true` widens nothing, so a
  409 `idempotency_in_progress` returns at once for you to read the state.
- The key is made once per call, the body is encoded once, and every failure reports the key and
  how many attempts the call started.

The idempotency key deduplicates acceptance of a request. It does not make delivery exactly-once.

Set it with `new MsgmcpClient(..., maxRetries: n, totalTimeout: s)` or
`new Runtime(..., maxRetries: n, totalTimeout: s)`, in seconds, and per call with
`$api->withMaxRetries(0)`, a copy that wins. `maxRetries: 0` restores one attempt per call. PHP has
no call-cancel API, so a wait is bounded by the total deadline only.

A custom `Exchange` that ignores `$timeoutSeconds` may run an attempt longer than its share; a new
attempt still starts only inside the total deadline.

## Quickstart

```php
use Msgmcp\Core\Runtime;
use Msgmcp\Generated\MsgmcpApi;
use Msgmcp\Generated\Model\WebhookEndpointsEndpointCreate;

$api = new MsgmcpApi(new Runtime(publicOrigin: $publicOrigin, p5Origin: $p5Origin, apiKey: $apiKey,
    workspaceId: $workspaceId));
$endpoints = $api->webhooks->listEndpoints();
$raw = $api->messages->send(Msgmcp\Generated\Model\MessageComposition::fromJson($composition), $persistedIdempotencyKey);
```

`Msgmcp\MsgmcpClient` keeps the original 17 customer methods (`send`, `preview`, `getMessage`,
`listMessages`, `searchMessages`, `summarizeMessages`, `messageMetrics`, `exportMessages`,
`createMedia`, `getMedia`, `listSenders`, `listSuppressions`, `getWalletBalance`,
`listWalletEntries`, `exportWalletEntries`, `getCurrentPricing`, `createQuote`) with their
friendlier inputs and projections; each validates its input and delegates to the generated
operation of the same name (`$client->api()` exposes the rest):

```php
use Msgmcp\MsgmcpClient;
use Msgmcp\Models\{Classification, Composition, MessageType, Mode};

$client = new MsgmcpClient($publicOrigin, $p5Origin, $apiKey);
$message = $client->send(new Composition($senderId, '+821012341234',
    Classification::Transactional, Mode::Normal, MessageType::Sms, 'Hello'), $persistedIdempotencyKey);
// Persist $message->messageId; delivery_unknown is a state, not a retry signal.
```

| PHP method | Authority | Method/path |
|---|---|---|
| send | P5 | POST /v1/messages |
| preview | P5 | POST /v1/messages/preview |
| getMessage | P5 | GET /v1/messages/{id} |
| listMessages | P5 | GET /v1/messages |
| searchMessages (`$sort` `'identifier'` or `'recent'`, newest first) | P5 | GET /v1/messages/search |
| summarizeMessages | P5 | GET /v1/messages/summary |
| messageMetrics | P5 | GET /v1/messages/metrics |
| exportMessages | P5 | GET /v1/messages/export |
| createMedia | P5 | POST /v1/media |
| getMedia | P5 | GET /v1/media/{id} |
| listSenders | public | GET /v1/senders |
| listSuppressions | public | GET /v1/suppressions |
| getWalletBalance | public | GET /v1/wallet/balance |
| getCurrentPricing | public | GET /v1/pricing/rates |
| exportWalletEntries | public | GET /v1/wallet/entries/export |
| createQuote | public | POST /v1/pricing/quotes |
| listWalletEntries | public | GET /v1/wallet/entries |

The contract's `messages.messageMetrics` declares no query parameters, so `messageMetrics()`
validates its window locally and the server applies its own.

## Operations

Generated from the contract (`~` is `/v1/workspaces/{workspace_id}`, bound by the runtime).

| Call | Method/path | Origin | Scope | Idempotency-Key |
|---|---|---|---|---|
| `$api->automation->archiveWorkflow` | POST ~/automation/workflows/{workflow_id}/archive | public | automation:write |  |
| `$api->automation->cancelRun` | POST ~/automation/runs/{run_id}/cancel | public | automation:write |  |
| `$api->automation->createExclusion` | POST ~/automation-exclusions | public | automation:write | required |
| `$api->automation->createExclusionLink` | POST ~/automation-exclusions/links | public | automation:write | required |
| `$api->automation->createRoutineEvent` | POST ~/automation-routines/{feature_key}/events | public | automation:trigger | required, may hold (202) |
| `$api->automation->getCommerceConnection` | GET ~/automation/commerce/connections/{connection_id} | public | automation:read |  |
| `$api->automation->getRun` | GET ~/automation/runs/{run_id} | public | automation:read |  |
| `$api->automation->getWorkflow` | GET ~/automation/workflows/{workflow_id} | public | automation:read |  |
| `$api->automation->getWorkflowVersion` | GET ~/automation/workflows/{workflow_id}/versions/{version} | public | automation:read |  |
| `$api->automation->listCommerceConnections` | GET ~/automation/commerce/connections | public | automation:read |  |
| `$api->automation->listExclusions` | GET ~/automation-exclusions | public | automation:read |  |
| `$api->automation->listRoutinePendingPreview` | GET ~/automation-routines/{feature_key}/pending-preview | public | automation:read |  |
| `$api->automation->listRoutines` | GET ~/automation-routines | public | automation:read |  |
| `$api->automation->listRuns` | GET ~/automation/runs | public | automation:read |  |
| `$api->automation->listWorkflows` | GET ~/automation/workflows | public | automation:read |  |
| `$api->automation->pauseWorkflow` | POST ~/automation/workflows/{workflow_id}/pause | public | automation:write |  |
| `$api->automation->releaseExclusion` | POST ~/automation-exclusions/{exclusion_id}/release | public | automation:write | required |
| `$api->billing->createQuote` | POST /v1/pricing/quotes | public | billing:quote | required |
| `$api->billing->exportWalletEntries` | GET /v1/wallet/entries/export | public | wallet:read |  |
| `$api->billing->getCurrentPricing` | GET /v1/pricing/rates | public | billing:quote |  |
| `$api->billing->getProofDocument` | GET ~/proof-documents/{document_id} | public | wallet:read |  |
| `$api->billing->getWalletBalance` | GET /v1/wallet/balance | public | wallet:read |  |
| `$api->billing->listAutoRechargeAttempts` | GET ~/auto-recharge-attempts | public | wallet:read |  |
| `$api->billing->listAutoRechargeSettings` | GET ~/auto-recharge-settings | public | wallet:read |  |
| `$api->billing->listGrantedCredit` | GET ~/granted-credit | public | wallet:read |  |
| `$api->billing->listProofDocumentView` | GET ~/proof-documents/{document_id}/view | public | wallet:read |  |
| `$api->billing->listProofDocuments` | GET ~/proof-documents | public | wallet:read |  |
| `$api->billing->listPurchasedBalanceExpiry` | GET ~/purchased-balance-expiry | public | wallet:read |  |
| `$api->billing->listSettlementPeriods` | GET ~/settlement-periods | public | wallet:read |  |
| `$api->billing->listVirtualAccount` | GET ~/virtual-account | public | wallet:read |  |
| `$api->billing->listWalletAlertSettings` | GET ~/wallet-alert-settings | public | wallet:read |  |
| `$api->billing->listWalletEntries` | GET /v1/wallet/entries | public | wallet:read |  |
| `$api->channels->getKakaoProfile` | GET ~/kakao/profiles/{profile_id} | public | channel:read |  |
| `$api->channels->getRcsConnectionBrandRcsStatistics` | GET ~/rcs/connections/{connection_id}/brands/{brand_id}/rcs-statistics/{kind} | public | channel:read |  |
| `$api->channels->getRcsConnectionBrandTemplateFallback` | GET ~/rcs/connections/{connection_id}/brands/{brand_id}/template-fallbacks/{messagebase_id} | public | channel:read |  |
| `$api->channels->listKakaoProfileAdChannel` | GET ~/kakao-profiles/{profile_id}/ad-channel | public | channel:read |  |
| `$api->channels->listKakaoProfileAdChannelEligibility` | GET ~/kakao-profiles/{profile_id}/ad-channel/eligibility | public | channel:read |  |
| `$api->channels->listKakaoProfileGroupAssignments` | GET ~/kakao/profiles/{profile_id}/group-assignments | public | channel:read |  |
| `$api->channels->listKakaoProfiles` | GET ~/kakao/profiles | public | channel:read |  |
| `$api->channels->listRcsConnectionBrandBrandLayouts` | GET ~/rcs/connections/{connection_id}/brands/{brand_id}/brand-layouts | public | channel:read |  |
| `$api->channels->listRcsConnectionBrandChatbotAdminAvailability` | GET ~/rcs/connections/{connection_id}/brands/{brand_id}/chatbot-admin/{chatbot_id}/availability | public | channel:read |  |
| `$api->channels->listRcsConnectionBrandTemplateFallbacks` | GET ~/rcs/connections/{connection_id}/brands/{brand_id}/template-fallbacks | public | channel:read |  |
| `$api->contacts->applyImport` | POST ~/contact-imports/{import_id}/apply | public | contact:write | required |
| `$api->contacts->cancelImport` | POST ~/contact-imports/{resource_id}/cancel | public | contact:write | required |
| `$api->contacts->cancelTransferJob` | POST ~/contact-transfer-jobs/{resource_id}/cancel | public | contact:write | required |
| `$api->contacts->cleanGroupMembership` | POST ~/group-memberships:clean | public | contact:write | required |
| `$api->contacts->cleanPreviewGroupMembership` | POST ~/group-memberships:clean-preview | public | contact:write |  |
| `$api->contacts->compareGroup` | GET ~/groups:compare | public | contact:read |  |
| `$api->contacts->copyGroupMembership` | POST ~/group-memberships:copy | public | contact:write | required |
| `$api->contacts->createBlock` | POST ~/contact-blocks | public | suppression:write | required |
| `$api->contacts->createContact` | POST ~/contacts | public | contact:write | required |
| `$api->contacts->createGroup` | POST ~/groups | public | contact:write | required |
| `$api->contacts->createImport` | POST ~/contact-imports | public | contact:write | required |
| `$api->contacts->createImportUpload` | POST ~/contact-import-uploads | public | contact:write | required |
| `$api->contacts->createImportUploadContent` | POST ~/contact-import-uploads/{resource_id}/content | public | contact:write | required |
| `$api->contacts->createRecipientFile` | POST ~/recipient-files | public | contact:write |  |
| `$api->contacts->createRecipientFileInput` | POST ~/recipient-file-inputs | public | contact:write |  |
| `$api->contacts->createUnsubscribe080Import` | POST ~/unsubscribe-080-imports | public | suppression:write | required |
| `$api->contacts->deleteBlock` | DELETE ~/contact-blocks/{resource_id} | public | suppression:write | required |
| `$api->contacts->deleteContact` | DELETE ~/contacts/{contact_id} | public | contact:write | required |
| `$api->contacts->deleteGroup` | DELETE ~/groups/{group_id} | public | contact:write | required |
| `$api->contacts->deleteGroupMember` | DELETE ~/groups/{group_id}/members/{contact_id} | public | contact:write | required |
| `$api->contacts->getBlock` | GET ~/contact-blocks/{resource_id} | public | suppression:read |  |
| `$api->contacts->getContact` | GET ~/contacts/{contact_id} | public | contact:read |  |
| `$api->contacts->getGroup` | GET ~/groups/{group_id} | public | contact:read |  |
| `$api->contacts->getImport` | GET ~/contact-imports/{import_id} | public | contact:read |  |
| `$api->contacts->getRecipientFile` | GET ~/recipient-files/{file_id} | public | contact:read |  |
| `$api->contacts->getRecipientFileRestore` | GET ~/recipient-file-restores/{restore_id} | public | contact:read |  |
| `$api->contacts->getTransferJob` | GET ~/contact-transfer-jobs/{resource_id} | public | contact:read |  |
| `$api->contacts->importImportUpload` | POST ~/contact-import-uploads/{resource_id}/import | public | contact:write | required |
| `$api->contacts->listBlocklistUnification` | GET ~/blocklist-unification | public | suppression:read |  |
| `$api->contacts->listBlocks` | GET ~/contact-blocks | public | suppression:read |  |
| `$api->contacts->listContacts` | GET ~/contacts | public | contact:read |  |
| `$api->contacts->listGroups` | GET ~/groups | public | contact:read |  |
| `$api->contacts->listImportReport` | GET ~/contact-imports/{resource_id}/report | public | contact:read |  |
| `$api->contacts->listImportRows` | GET ~/contact-imports/{import_id}/rows | public | contact:read |  |
| `$api->contacts->listImports` | GET ~/contact-imports | public | contact:read |  |
| `$api->contacts->listTransferJobs` | GET ~/contact-transfer-jobs | public | contact:read |  |
| `$api->contacts->moveGroupMembership` | POST ~/group-memberships:move | public | contact:write | required |
| `$api->contacts->peekImportUpload` | GET ~/contact-import-uploads/{resource_id}/peek | public | contact:read |  |
| `$api->contacts->removeGroupMembership` | POST ~/group-memberships:remove | public | contact:write | required |
| `$api->contacts->restoreBlock` | POST ~/contact-blocks/{resource_id}/restore | public | suppression:write | required |
| `$api->contacts->restoreContact` | POST ~/contacts/{contact_id}/restore | public | contact:write | required |
| `$api->contacts->restoreGroup` | POST ~/groups/{group_id}/restore | public | contact:write | required |
| `$api->contacts->restoreRecipientFileInput` | POST ~/recipient-file-inputs/{input_id}/restore | public | contact:write |  |
| `$api->contacts->searchAddressBook` | GET ~/address-book/search | public | contact:read |  |
| `$api->contacts->setGroupMember` | PUT ~/groups/{group_id}/members/{contact_id} | public | contact:write | required |
| `$api->contacts->updateContact` | PATCH ~/contacts/{contact_id} | public | contact:write | required |
| `$api->contacts->updateGroup` | PATCH ~/groups/{group_id} | public | contact:write | required |
| `$api->crm->countSegment` | POST ~/crm/segments:count | public | crm:read |  |
| `$api->crm->createAttribute` | POST ~/crm/attributes | public | crm:write |  |
| `$api->crm->createEventName` | POST ~/crm/event-names | public | crm:write | required |
| `$api->crm->createForm` | POST ~/crm/forms | public | crm:write | required |
| `$api->crm->createFormSubmissionReview` | POST ~/crm/forms/{form_id}/submissions/{submission_id}/review | public | crm:write |  |
| `$api->crm->createScoreRule` | POST ~/crm/score-rules | public | crm:write | required |
| `$api->crm->createSegment` | POST ~/crm/segments | public | crm:write | required |
| `$api->crm->createTag` | POST ~/crm/tags | public | crm:write | required |
| `$api->crm->deleteContactTag` | DELETE ~/crm/contacts/{contact_id}/tags/{tag_id} | public | crm:write |  |
| `$api->crm->deleteForm` | DELETE ~/crm/forms/{form_id} | public | crm:write |  |
| `$api->crm->deleteProfile` | DELETE ~/crm/profiles/{profile_id} | public | crm:privacy |  |
| `$api->crm->deleteScoreRule` | DELETE ~/crm/score-rules/{rule_id} | public | crm:write |  |
| `$api->crm->deleteSegment` | DELETE ~/crm/segments/{segment_id} | public | crm:write |  |
| `$api->crm->deleteTag` | DELETE ~/crm/tags/{tag_id} | public | crm:write |  |
| `$api->crm->exportProfile` | GET ~/crm/profiles/{profile_id}/export | public | crm:privacy |  |
| `$api->crm->getForm` | GET ~/crm/forms/{form_id} | public | crm:read |  |
| `$api->crm->getProfile` | GET ~/crm/profiles/{profile_id} | public | crm:read |  |
| `$api->crm->getSegment` | GET ~/crm/segments/{segment_id} | public | crm:read |  |
| `$api->crm->listAttributes` | GET ~/crm/attributes | public | crm:read |  |
| `$api->crm->listCampaigns` | GET ~/crm/campaigns | public | crm:read |  |
| `$api->crm->listContactSends` | GET ~/crm/contacts/{contact_id}/sends | public | crm:read |  |
| `$api->crm->listContactTags` | GET ~/crm/contacts/{contact_id}/tags | public | crm:read |  |
| `$api->crm->listEventNames` | GET ~/crm/event-names | public | crm:read |  |
| `$api->crm->listEvents` | GET ~/crm/events | public | crm:read |  |
| `$api->crm->listFormSubmissions` | GET ~/crm/forms/{form_id}/submissions | public | crm:read |  |
| `$api->crm->listForms` | GET ~/crm/forms | public | crm:read |  |
| `$api->crm->listProfileScore` | GET ~/crm/profiles/{profile_id}/score | public | crm:read |  |
| `$api->crm->listScoreRules` | GET ~/crm/score-rules | public | crm:read |  |
| `$api->crm->listScoreSettings` | GET ~/crm/score-settings | public | crm:read |  |
| `$api->crm->listSegments` | GET ~/crm/segments | public | crm:read |  |
| `$api->crm->listSettings` | GET ~/crm/settings | public | crm:read |  |
| `$api->crm->listTags` | GET ~/crm/tags | public | crm:read |  |
| `$api->crm->listUsage` | GET ~/crm/usage | public | crm:read |  |
| `$api->crm->setContactTag` | PUT ~/crm/contacts/{contact_id}/tags/{tag_id} | public | crm:write |  |
| `$api->crm->updateAttribute` | PATCH ~/crm/attributes/{key} | public | crm:write |  |
| `$api->crm->updateEventName` | PATCH ~/crm/event-names/{name_id} | public | crm:write |  |
| `$api->crm->updateForm` | PATCH ~/crm/forms/{form_id} | public | crm:write |  |
| `$api->crm->updateScoreRule` | PATCH ~/crm/score-rules/{rule_id} | public | crm:write |  |
| `$api->crm->updateScoreSettings` | PATCH ~/crm/score-settings | public | crm:write |  |
| `$api->crm->updateSegment` | PATCH ~/crm/segments/{segment_id} | public | crm:write |  |
| `$api->crm->updateTag` | PATCH ~/crm/tags/{tag_id} | public | crm:write |  |
| `$api->crmIngest->batch` | POST /v1/batch | crm_ingest | - |  |
| `$api->crmIngest->createClientBatch` | POST /v1/client/batch | crm_ingest | - |  |
| `$api->crmIngest->identify` | POST /v1/identify | crm_ingest | - |  |
| `$api->crmIngest->track` | POST /v1/track | crm_ingest | - |  |
| `$api->messages->aggregateMessages` | GET /v1/messages/aggregate | p5 | message:read |  |
| `$api->messages->cancelKakaoAlimtalkMessage` | POST ~/kakao/alimtalk/messages/{message_id}/cancel | public | message:send | may hold (202) |
| `$api->messages->cancelKakaoAlimtalkMessageGroup` | POST ~/kakao/alimtalk/message-groups/{group_id}/cancel | public | message:send | may hold (202) |
| `$api->messages->createAudienceSnapshot` | POST ~/audience-snapshots | public | message:send |  |
| `$api->messages->createBatch` | POST ~/message-batches | public | message:send | required, may hold (202) |
| `$api->messages->createKakaoAlimtalkMessage` | POST ~/kakao/alimtalk/messages | public | message:send | required, may hold (202) |
| `$api->messages->createKakaoAlimtalkMessageGroup` | POST ~/kakao/alimtalk/message-groups | public | message:send | required, may hold (202) |
| `$api->messages->createKakaoBrandMessage` | POST ~/kakao/brand-messages | public | message:send | required, may hold (202) |
| `$api->messages->createKakaoBrandMessageGroup` | POST ~/kakao/brand-message-groups | public | message:send | required, may hold (202) |
| `$api->messages->createKakaoBroadcast` | POST ~/kakao/broadcasts | public | message:send | may hold (202) |
| `$api->messages->createKakaoBroadcastEstimate` | POST ~/kakao/broadcast-estimates | public | billing:quote |  |
| `$api->messages->createKakaoBroadcastTermination` | POST ~/kakao/broadcasts/{broadcast_id}/termination | public | message:send | may hold (202) |
| `$api->messages->createKakaoSendGroupCancellation` | POST ~/kakao/send-groups/{group_id}/cancellation | public | message:send | may hold (202) |
| `$api->messages->createMedia` | POST /v1/media | p5 | message:send | required |
| `$api->messages->createRcsMessage` | POST ~/rcs/messages | public | message:send | required, may hold (202) |
| `$api->messages->createRcsMessageGroup` | POST ~/rcs/message-groups | public | message:send | required, may hold (202) |
| `$api->messages->createWorkspaceMessageGroup` | POST ~/message-groups | public | message:send | required, may hold (202) |
| `$api->messages->dispatchNowKakaoSendGroup` | POST ~/kakao/send-groups/{group_id}/dispatch-now | public | message:send | may hold (202) |
| `$api->messages->exportMessages` | GET /v1/messages/export | p5 | message:read |  |
| `$api->messages->getBatch` | GET ~/message-batches/{batch_id} | public | message:read |  |
| `$api->messages->getKakaoAlimtalkMessage` | GET ~/kakao/alimtalk/messages/{message_id} | public | message:read |  |
| `$api->messages->getKakaoAlimtalkMessageGroup` | GET ~/kakao/alimtalk/message-groups/{group_id} | public | message:read |  |
| `$api->messages->getKakaoBrandMessage` | GET ~/kakao/brand-messages/{message_id} | public | message:read |  |
| `$api->messages->getKakaoBrandMessageGroup` | GET ~/kakao/brand-message-groups/{group_id} | public | message:read |  |
| `$api->messages->getKakaoBroadcast` | GET ~/kakao/broadcasts/{broadcast_id} | public | message:read |  |
| `$api->messages->getMedia` | GET /v1/media/{media_id} | p5 | message:read |  |
| `$api->messages->getMessage` | GET /v1/messages/{message_id} | p5 | message:read |  |
| `$api->messages->getMessagingExperiment` | GET ~/messaging-experiments/{experiment_id} | public | message:read |  |
| `$api->messages->getWorkspaceMessageGroup` | GET ~/message-groups/{reservation_id} | public | message:read |  |
| `$api->messages->listGroupFailedRecipients` | GET ~/message-groups/{reservation_id}/failed-recipients | public | message:read |  |
| `$api->messages->listGroupFailureSummary` | GET ~/message-groups/{reservation_id}/failure-summary | public | message:read |  |
| `$api->messages->listGroupMessageGroupContext` | GET ~/message-groups/messages/{message_id}/group-context | public | message:read |  |
| `$api->messages->listGroupRates` | GET ~/message-groups/rates | public | billing:quote |  |
| `$api->messages->listKakaoAlimtalkMessageGroups` | GET ~/kakao/alimtalk/message-groups | public | message:read |  |
| `$api->messages->listKakaoAlimtalkMessages` | GET ~/kakao/alimtalk/messages | public | message:read |  |
| `$api->messages->listKakaoBrandMessageGroups` | GET ~/kakao/brand-message-groups | public | message:read |  |
| `$api->messages->listKakaoBrandMessages` | GET ~/kakao/brand-messages | public | message:read |  |
| `$api->messages->listKakaoBrandTemplateFallback` | GET ~/kakao/brand-templates/{template_id}/fallback | public | template:read |  |
| `$api->messages->listMessages` | GET /v1/messages | p5 | message:read |  |
| `$api->messages->listMessagingExperiments` | GET ~/messaging-experiments | public | message:read |  |
| `$api->messages->listShortLinkMetrics` | GET /v1/messages/short-link-metrics | public | message:read |  |
| `$api->messages->listWorkspaceMessageGroups` | GET ~/message-groups | public | message:read |  |
| `$api->messages->messageMetrics` | GET /v1/messages/metrics | p5 | message:read |  |
| `$api->messages->pauseKakaoBroadcast` | POST ~/kakao/broadcasts/{broadcast_id}/pause | public | message:send | may hold (202) |
| `$api->messages->preview` | POST /v1/messages/preview | p5 | message:send |  |
| `$api->messages->resendGroup` | POST ~/message-groups/{source_group_id}/resend | public | message:send | required, may hold (202) |
| `$api->messages->resendSourceGroup` | GET ~/message-groups/{source_group_id}/resend-source | public | message:read |  |
| `$api->messages->resumeKakaoBroadcast` | POST ~/kakao/broadcasts/{broadcast_id}/resume | public | message:send | may hold (202) |
| `$api->messages->searchMessages` | GET /v1/messages/search | p5 | message:read |  |
| `$api->messages->send` | POST /v1/messages | p5 | message:send | required, may hold (202) |
| `$api->messages->summarizeMessages` | GET /v1/messages/summary | p5 | message:read |  |
| `$api->reservations->cancelRepeatPlan` | POST ~/reservation-repeat-plans/{plan_id}/cancel | public | message:send | required, may hold (202) |
| `$api->reservations->cancelRepeatPlanRound` | POST ~/reservation-repeat-plans/{plan_id}/rounds/{ordinal}/cancel | public | message:send | required, may hold (202) |
| `$api->reservations->cancelReservation` | POST ~/reservations/{reservation_id}/cancel | public | message:send | required, may hold (202) |
| `$api->reservations->cancelSplitGroup` | POST ~/reservation-split-groups/{group_id}/cancel | public | message:send | required, may hold (202) |
| `$api->reservations->cancelSplitGroupBatch` | POST ~/reservation-split-groups/{group_id}/batches/{ordinal}/cancel | public | message:send | required, may hold (202) |
| `$api->reservations->createRepeatPlan` | POST ~/reservation-repeat-plans | public | message:send | required, may hold (202) |
| `$api->reservations->createReservation` | POST ~/reservations | public | message:send | required, may hold (202) |
| `$api->reservations->createSplitGroup` | POST ~/reservation-split-groups | public | message:send | required, may hold (202) |
| `$api->reservations->dispatchNowReservation` | POST ~/reservations/{reservation_id}/dispatch-now | public | message:send | required, may hold (202) |
| `$api->reservations->getRepeatPlan` | GET ~/reservation-repeat-plans/{plan_id} | public | message:read |  |
| `$api->reservations->getReservation` | GET ~/reservations/{reservation_id} | public | message:read |  |
| `$api->reservations->getSplitGroup` | GET ~/reservation-split-groups/{group_id} | public | message:read |  |
| `$api->reservations->listDashboard` | GET ~/reservation-dashboard | public | message:read |  |
| `$api->reservations->listRepeatPlans` | GET ~/reservation-repeat-plans | public | message:read |  |
| `$api->reservations->listReservations` | GET ~/reservations | public | message:read |  |
| `$api->reservations->listSplitGroups` | GET ~/reservation-split-groups | public | message:read |  |
| `$api->reservations->rescheduleReservation` | POST ~/reservations/{reservation_id}/reschedule | public | message:send | required, may hold (202) |
| `$api->senders->createSender` | POST /v1/senders | public | sender:write | may hold (202) |
| `$api->senders->getCompanyRegistration` | GET ~/company-registrations/{company_id} | public | sender:read |  |
| `$api->senders->getSender` | GET /v1/senders/{sender_id} | public | sender:read |  |
| `$api->senders->getWorkspaceSender` | GET ~/senders/{sender_id} | public | sender:read |  |
| `$api->senders->listBlockCallAssignment` | GET ~/block-call-assignment | public | suppression:read |  |
| `$api->senders->listComposerSenders` | GET /v1/composer-senders | public | sender:read |  |
| `$api->senders->listHistory` | GET ~/senders/{sender_id}/history | public | sender:read |  |
| `$api->senders->listNumberLimits` | GET ~/sender-number-limits | public | sender:read |  |
| `$api->senders->listRegistration` | GET ~/senders/{sender_id}/registration | public | sender:read |  |
| `$api->senders->listSendRestriction` | GET ~/send-restriction | public | sender:read |  |
| `$api->senders->listSenderHistory` | GET /v1/senders/{sender_id}/history | public | sender:read |  |
| `$api->senders->listSenders` | GET /v1/senders | public | sender:read |  |
| `$api->senders->listWorkspaceSenders` | GET ~/senders | public | sender:read |  |
| `$api->suppressions->createSuppression` | POST /v1/suppressions | public | suppression:write |  |
| `$api->suppressions->listSuppressions` | GET /v1/suppressions | public | suppression:read |  |
| `$api->suppressions->releaseSuppression` | POST /v1/suppressions/{suppression_id}/release | public | suppression:write |  |
| `$api->templates->createKakaoBrandAsset` | POST ~/kakao/brand-assets | public | template:write |  |
| `$api->templates->createSavedText` | POST ~/saved-texts | p5 | template:write | required |
| `$api->templates->deleteSavedText` | DELETE ~/saved-texts/{saved_text_id} | p5 | template:write | required |
| `$api->templates->getKakaoProfileBrandTemplate` | GET ~/kakao/profiles/{profile_id}/brand-templates/{template_id} | public | template:read |  |
| `$api->templates->getKakaoProfileTemplate` | GET ~/kakao/profiles/{profile_id}/templates/{template_id} | public | template:read |  |
| `$api->templates->getRcsConnectionBrandTemplate` | GET ~/rcs/connections/{connection_id}/brands/{brand_id}/templates/{messagebase_id} | public | template:read |  |
| `$api->templates->getRcsConnectionBrandTemplateCommonFormat` | GET ~/rcs/connections/{connection_id}/brands/{brand_id}/template-common-formats/{messagebase_id} | public | template:read |  |
| `$api->templates->getRcsConnectionBrandTemplateFile` | GET ~/rcs/connections/{connection_id}/brands/{brand_id}/template-files/{file_id} | public | template:read |  |
| `$api->templates->getRcsConnectionBrandTemplateForm` | GET ~/rcs/connections/{connection_id}/brands/{brand_id}/template-forms/{form_id} | public | template:read |  |
| `$api->templates->getRcsConnectionBrandTemplateOperation` | GET ~/rcs/connections/{connection_id}/brands/{brand_id}/template-operations/{attempt_id} | public | template:read |  |
| `$api->templates->getSavedText` | GET ~/saved-texts/{saved_text_id} | p5 | template:read |  |
| `$api->templates->listKakaoBrandAssets` | GET ~/kakao/brand-assets | public | template:read |  |
| `$api->templates->listKakaoProfileBrandTemplates` | GET ~/kakao/profiles/{profile_id}/brand-templates | public | template:read |  |
| `$api->templates->listKakaoProfileTemplateTrash` | GET ~/kakao/profiles/{profile_id}/templates/trash | public | template:read |  |
| `$api->templates->listKakaoProfileTemplates` | GET ~/kakao/profiles/{profile_id}/templates | public | template:read |  |
| `$api->templates->listKakaoQuickUseTemplates` | GET ~/kakao/quick-use-templates | public | template:read |  |
| `$api->templates->listKakaoTemplateCategories` | GET ~/kakao/template-categories | public | template:read |  |
| `$api->templates->listRcsConnectionBrandTemplateCommonFormats` | GET ~/rcs/connections/{connection_id}/brands/{brand_id}/template-common-formats | public | template:read |  |
| `$api->templates->listRcsConnectionBrandTemplateFormLogo` | GET ~/rcs/connections/{connection_id}/brands/{brand_id}/template-forms/{form_id}/logo | public | template:read |  |
| `$api->templates->listRcsConnectionBrandTemplateForms` | GET ~/rcs/connections/{connection_id}/brands/{brand_id}/template-forms | public | template:read |  |
| `$api->templates->listRcsConnectionBrandTemplateOperationLookups` | GET ~/rcs/connections/{connection_id}/brands/{brand_id}/template-operation-lookups | public | template:read | required |
| `$api->templates->listRcsConnectionBrandTemplates` | GET ~/rcs/connections/{connection_id}/brands/{brand_id}/templates | public | template:read |  |
| `$api->templates->listSavedTexts` | GET ~/saved-texts | p5 | template:read |  |
| `$api->templates->updateSavedText` | PATCH ~/saved-texts/{saved_text_id} | p5 | template:write | required |
| `$api->webhooks->createEndpoint` | POST ~/webhook-endpoints | public | webhook:write |  |
| `$api->webhooks->deleteEndpoint` | DELETE ~/webhook-endpoints/{endpoint_id} | public | webhook:write |  |
| `$api->webhooks->listEndpointDeliveries` | GET ~/webhook-endpoints/{endpoint_id}/deliveries | public | webhook:read |  |
| `$api->webhooks->listEndpoints` | GET ~/webhook-endpoints | public | webhook:read |  |
| `$api->webhooks->rotateSecretEndpoint` | POST ~/webhook-endpoints/{endpoint_id}/rotate-secret | public | webhook:write |  |
| `$api->webhooks->testEndpoint` | POST ~/webhook-endpoints/{endpoint_id}/test | public | webhook:write |  |
| `$api->webhooks->updateEndpoint` | PATCH ~/webhook-endpoints/{endpoint_id} | public | webhook:write |  |

## Errors

Every failure is a `Msgmcp\MsgmcpException` with `kind` (`ErrorKind`: validation, http,
network, aborted, protocol, body_search_not_enabled), `status`, `errorCode`, `requestId` and
`reason`. Codes come only from the declared vocabularies (the contract's `x-msgmcp-error-codes` plus the gate and route codes); anything else is `http_error`. A refusal also reports its envelope (p1, p2, error_string) and Retry-After seconds. Typed subclasses:

- `PostApprovalPendingException` (202 `post_approval_pending`): the send is held for an
  OWNER/ADMIN approval; carries `approvalId`, `expiresAt`, `replayed`. Nothing was sent.
- `SendAuthRequiredException` (`send_auth_required`): carries `reason`, `senderId`, `bulk`.

The gate codes `post_approval_rate_limited`, `send_body_noncanonical`, `send_body_unreadable`,
`send_body_too_large`, `send_sender_required`, `credential_binding_mismatch` and the content
codes `content_held`, `content_blocked`, `content_hold_failed` surface as `errorCode`;
`foreign_access_denied` surfaces with its `reason`.

## Webhook signature verification

```php
// $rawBody is the request body exactly as received, never re-serialised JSON.
$authentic = Msgmcp\WebhookSignature::verify($rawBody, $signatureHeader, $timestampHeader, $endpointSecret);
```

HMAC-SHA256 over `<Msgmcp-Timestamp>.<raw body>` keyed by the whole `whsec_` secret; any
matching `v1=` entry is accepted; the default tolerance is 300 seconds. Request-supplied input
answers `false` and never throws; only a malformed secret or a negative tolerance throws.

## CRM ingest

```php
use Msgmcp\Crm\{CrmIngestClient, IdentityTokens, Track};

$crm = new CrmIngestClient($publicOrigin, $eventKey);           // msk_ev_<id>.<secret>
$sent = $crm->track(new Track('order.completed', 'user-42', properties: ['total' => 39000]));
// Persist $sent->eventId if the event may be resent; a resend counts as a duplicate.
$token = IdentityTokens::sign('user-42', $workspaceId, 86400, $identitySecret, $kid);
```

Items are validated locally in the contract's precedence order; `batch` cuts requests at 500
items / 512 KB and reports `unsent` indexes with the error when a request fails as a whole.
Retries are off by default; `new CrmIngestClient($origin, $key, maxRetries: 3)` retries 429,
5xx and network failures with the contract backoff (safe: ingest deduplicates on event id).

## Layout

- Runtime core (hand-written): `src/Core/` (`Runtime`, `Exchange`/`CurlExchange`, `Wire`, `Body`,
  `Refusal`, strict JSON, parameter rules), `MsgmcpException` and its subclasses,
  `WebhookSignature`, `src/Crm/` (ingest + identity token).
- Generated (never edited): `src/Generated/` (`MsgmcpApi`, `<Family>Api` + `<Family>Ops<N>`
  traits, `ErrorCodes`) and `src/Generated/Model/` (one class or enum per contract type).
- Customer facade: `MsgmcpClient`, `src/Models/`, `src/Operations/` (input checks and answer
  projections over the generated operations).

## License

Apache License 2.0; see `LICENSE`. Copyright 2026 주식회사 메시지오 (Messagio Inc.).
