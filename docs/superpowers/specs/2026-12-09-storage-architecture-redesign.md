# Storage Architecture & WorkflowStateRepositoryInterface Redesign

## Status
Superseded (2026-12-21) — The 13-table normalized AST schema and `App\Storage\` / `app/code/PHPArazzo/Storage/` draft layouts are superseded by immutable versioned document storage (`PHP-Arazzo/php-arazzo#656`) and the multi-framework ecosystem design (`drupal-arazzo/docs/superpowers/specs/2026-12-21-ecosystem-bridges-milestones-and-docs-design.md`). ACID guarantees and platform CLI parity from this document remain active in the lockstep `1.0.0-alpha` and `1.0.0-beta` milestones.

## Date
2026-12-09

## Intent

The `WorkflowStateRepositoryInterface` currently exists in `php-arazzo/arazzo-contracts` but has no platform adapter implementations (only `StoredWorkflowStateRepository` in the engine package wraps `StateStoreInterface`). As we add Drupal, Magento 2, and Symfony platforms, we need to:

1. Redesign `WorkflowStateRepositoryInterface` to be a clean, implementable port
2. Define the database schema for workflow state storage per platform
3. Define ACID guarantees for execution state transitions
4. Identify all storage ports that need per-platform implementations

---

## Current State Analysis

### WorkflowStateRepositoryInterface (contracts)
```php
interface WorkflowStateRepositoryInterface
{
    public function save(string $executionId, WorkflowContextInterface $state): void;
    public function load(string $executionId): ?WorkflowContextInterface;
    public function delete(string $executionId): void;
}
```

### StoredWorkflowStateRepository (engine, wraps StateStoreInterface)
- Wraps `StateStoreInterface` (Redis hot state)
- Versioned envelope: `{"version": 1, "stepState": "...", "payload": {...}}`
- Backward-compatible with raw payloads
- `loadStepState()` reads step state without full hydration

### ExecutionStoreInterface (runner)
- `saveState/loadState/deleteState` — hot state in Redis
- `markStarted/markCompleted` — execution lifecycle in DB
- `saveCorrelation/findCorrelation/consumeCorrelation/hasPendingCorrelations` — pending correlations in DB
- **No ACID guarantees** — hot state (Redis) and lifecycle (DB) are separate stores

### Database tables (Laravel migrations)
| Table | Purpose | Engine |
|---|---|---|
| `arazzo_definitions` | Workflow document storage | InnoDB |
| `arazzo_executions` | Execution lifecycle (status, timestamps) | InnoDB |
| `arazzo_events` | Append-only event log | InnoDB |
| `arazzo_pending_correlations` | Suspended step correlations | InnoDB |

---

## Redesign: WorkflowStateRepositoryInterface

### Problem with current interface

1. **Tightly coupled to `WorkflowContextInterface`** — the interface takes/consumes `WorkflowContextInterface` directly, making it hard to implement in non-Laravel platforms without importing the contracts spec types
2. **No versioning strategy** — the engine implementation handles versioning internally, but the interface doesn't expose it
3. **No step-level state queries** — `loadStepState()` exists only on the implementation, not the interface
4. **No ACID boundary** — `save()` doesn't specify transaction boundaries or isolation guarantees
5. **No existence check** — no `has()` or `exists()` method
6. **No TTL/configuration** — TTL is baked into the engine implementation, not configurable per-platform

### Redesigned interface

```php
namespace Alama\Arazzo\Contracts\Interfaces;

use Alama\Arazzo\Contracts\Spec\Interfaces\WorkflowContextInterface;
use Alama\Arazzo\Contracts\Spec\Enum\StepState;

/**
 * Durable workflow state repository for pause/resume (spec D2, E2).
 *
 * Implementations MUST provide ACID guarantees for state transitions:
 * - save() must be atomic (all-or-nothing state persistence)
 * - load() must return the most recently saved state (read-your-writes)
 * - delete() must be idempotent
 *
 * @internal stays out of the advertised contract; not part of the public API surface
 */
interface WorkflowStateRepositoryInterface
{
    /**
     * Persist workflow context state for an execution.
     *
     * @param  array<string, mixed>  $payload  Raw serialized state payload
     * @param  string  $stepState  Current step state (pending|running|completed|failed|suspended)
     * @param  int|null  $ttlSeconds  Optional TTL override in seconds
     */
    public function save(string $executionId, array $payload, string $stepState, ?int $ttlSeconds = null): void;

    /**
     * Load workflow context state for an execution.
     *
     * @return array{version: int, stepState: string, payload: array<string, mixed>}|null
     */
    public function load(string $executionId): ?array;

    /**
     * Load only the step state without full hydration.
     */
    public function loadStepState(string $executionId): ?string;

    /**
     * Delete workflow state for an execution. Idempotent.
     */
    public function delete(string $executionId): void;

    /**
     * Check whether state exists for an execution.
     */
    public function has(string $executionId): bool;
}
```

**Changes from current:**
- `save()` takes `array $payload` + `string $stepState` instead of `WorkflowContextInterface` — platform-agnostic, serialization handled by document support layer
- `load()` returns raw array envelope instead of hydrated `WorkflowContextInterface` — hydration handled by document support layer
- Added `has()` method
- `loadStepState()` promoted to interface
- `ttlSeconds` parameter on `save()` for per-call TTL override
- ACID contract documented

---

## Database Schema Design (per platform)

Each platform owns its own tables. Schema is identical across platforms (for shared-table compatibility if desired), but migrations are platform-specific.

### Table: `arazzo_definitions`

| Column | Type | Null | Key | Default | Extra |
|---|---|---|---|---|---|
| `id` | CHAR(26) | NO | PRI | (ULID) | |
| `document_identity` | VARCHAR(255) | NO | MUL | | |
| `content_hash` | CHAR(64) | NO | | | |
| `raw_document` | JSON | NO | | | |
| `created_at` | TIMESTAMP | NO | | CURRENT_TIMESTAMP | |

**Indexes:** `PRIMARY KEY (id)`, `UNIQUE (document_identity, content_hash)`

### Table: `arazzo_executions`

| Column | Type | Null | Key | Default | Extra |
|---|---|---|---|---|---|
| `id` | CHAR(26) | NO | PRI | (ULID) | |
| `definition_id` | CHAR(26) | NO | MUL | | |
| `workflow_id` | VARCHAR(255) | NO | | | |
| `status` | VARCHAR(20) | NO | | 'running' | |
| `completed_at` | TIMESTAMP | YES | | NULL | |
| `created_at` | TIMESTAMP | NO | | CURRENT_TIMESTAMP | |
| `updated_at` | TIMESTAMP | NO | | CURRENT_TIMESTAMP | ON UPDATE | 

**Indexes:** `PRIMARY KEY (id)`, `KEY (definition_id)`, Foreign Key `definition_id -> arazzo_definitions.id (CASCADE)`

### Table: `arazzo_events`

| Column | Type | Null | Key | Default | Extra |
|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | NO | PRI | | AUTO_INCREMENT |
| `execution_id` | CHAR(26) | NO | MUL | | |
| `event_type` | VARCHAR(100) | NO | | | |
| `payload` | JSON | NO | | | |
| `created_at` | TIMESTAMP | NO | | CURRENT_TIMESTAMP | |

**Indexes:** `PRIMARY KEY (id)`, `KEY (execution_id)`, `KEY (created_at)` (for partitioning)

### Table: `arazzo_pending_correlations`

| Column | Type | Null | Key | Default | Extra |
|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | NO | PRI | | AUTO_INCREMENT |
| `correlation_id` | VARCHAR(255) | NO | UNI | | |
| `execution_id` | CHAR(26) | NO | MUL | | |
| `step_id` | VARCHAR(100) | NO | | | |
| `channel_path` | VARCHAR(255) | NO | | | |
| `expires_at` | TIMESTAMP | YES | MUL | NULL | |
| `created_at` | TIMESTAMP | NO | | CURRENT_TIMESTAMP | |

**Indexes:** `PRIMARY KEY (id)`, `UNIQUE (correlation_id)`, `KEY (execution_id)`, `KEY (expires_at)`

---

## Current State ACID Audit

The existing Laravel storage layer **violates multiple ACID properties**:

| Violation | Location | Impact |
|---|---|---|
| **No DB transactions** | `src/Persistence/*.php` | `DB::transaction()` is never called. Redis state + DB lifecycle can diverge with no recovery. |
| **`markStarted()` silently skips** | `DatabaseExecutionStore::markStarted()` line 61 | `insertOrIgnore()` masks duplicate execution starts — no error, no atomic check-and-set. |
| **Event append swallows errors** | `DatabaseEventLedger::append()` lines 27-36 | `catch (Throwable $e) { $logger?->warning(...) }` — event loss is silent; durability violated. |
| **No FK on `events.execution_id`** | `create_arazzo_events_table.php` | Index only, no FK. Partitioned Postgres version explicitly avoids FK. Orphaned events possible. |
| **No FK on `pending_correlations.execution_id`** | `create_arazzo_pending_correlations_table.php` | Index only, no FK. Orphaned correlations possible. |
| **No isolation level** | Throughout | Default driver isolation used; dirty reads possible on concurrent status checks. |
| **No cross-store coordination** | `DatabaseExecutionStore` | Redis `setex()` and DB `insertOrIgnore()` are separate operations with no two-phase commit. |

## ACID Contract (per platform — target state)

Each platform implementation **must** provide:

| Operation | Guarantee | Required Implementation |
|---|---|---|
| `markStarted()` | Atomic — fails if execution exists | Reject duplicate execution IDs; do not use `insertOrIgnore` |
| `markCompleted()` | Atomic status transition | `UPDATE ... WHERE status = 'running'` inside a DB transaction |
| `saveState()` + `markStarted()` | Atomic within execution | Wrap in `DB::transaction()` or equivalent; Redis + DB coordinated |
| `saveCorrelation()` | Atomic insert with dedup | `ON CONFLICT` / `INSERT IGNORE` / `MERGE` depending on platform |
| `findCorrelation()` + `consumeCorrelation()` | Atomic consume | `SELECT ... FOR UPDATE` + `DELETE` in transaction |
| Event append | Durable — no silent failures | Exceptions must propagate, not be swallowed |
| Referential integrity | FK enforcement | `events.execution_id` → `executions.id`; `pending_correlations.execution_id` → `executions.id` (where platform supports FKs) |

**Cross-store consistency:** Hot state (Redis/memory) and lifecycle (DB) must be coordinated within a transaction boundary. If the platform cannot span Redis+DB in one transaction, use a saga/compensation pattern: write to DB first, then Redis; on Redis failure, mark DB row as inconsistent for cleanup.

---

## Database Schema Design (per platform)

Each platform owns its own tables. Schema is identical across platforms (for shared-table compatibility if desired), but migrations are platform-specific.

### Table: `arazzo_definitions`

| Column | Type | Null | Key | Default | Extra |
|---|---|---|---|---|---|
| `id` | CHAR(26) | NO | PRI | (ULID) | |
| `document_identity` | VARCHAR(255) | NO | MUL | | |
| `content_hash` | CHAR(64) | NO | | | |
| `raw_document` | JSON | NO | | | |
| `created_at` | TIMESTAMP | NO | | CURRENT_TIMESTAMP | |

**Indexes:** `PRIMARY KEY (id)`, `UNIQUE (document_identity, content_hash)`

### Table: `arazzo_executions`

| Column | Type | Null | Key | Default | Extra |
|---|---|---|---|---|---|
| `id` | CHAR(26) | NO | PRI | (ULID) | |
| `definition_id` | CHAR(26) | NO | MUL | | |
| `workflow_id` | VARCHAR(255) | NO | | | |
| `status` | VARCHAR(20) | NO | | 'running' | |
| `completed_at` | TIMESTAMP | YES | | NULL | |
| `created_at` | TIMESTAMP | NO | | CURRENT_TIMESTAMP | |
| `updated_at` | TIMESTAMP | NO | | CURRENT_TIMESTAMP | ON UPDATE | 

**Indexes:** `PRIMARY KEY (id)`, `KEY (definition_id)`, Foreign Key `definition_id -> arazzo_definitions.id (CASCADE)`

### Table: `arazzo_events`

| Column | Type | Null | Key | Default | Extra |
|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | NO | PRI | | AUTO_INCREMENT |
| `execution_id` | CHAR(26) | NO | MUL | | |
| `event_type` | VARCHAR(100) | NO | | | |
| `payload` | JSON | NO | | | |
| `created_at` | TIMESTAMP | NO | | CURRENT_TIMESTAMP | |

**Indexes:** `PRIMARY KEY (id)`, `KEY (execution_id)`, `KEY (created_at)` (for partitioning)

**FK:** `execution_id -> arazzo_executions.id (CASCADE)` — required where platform supports FKs. Postgres partitioned variant cannot carry FK; use application-level cleanup instead.

### Table: `arazzo_pending_correlations`

| Column | Type | Null | Key | Default | Extra |
|---|---|---|---|---|---|
| `id` | BIGINT UNSIGNED | NO | PRI | | AUTO_INCREMENT |
| `correlation_id` | VARCHAR(255) | NO | UNI | | |
| `execution_id` | CHAR(26) | NO | MUL | | |
| `step_id` | VARCHAR(100) | NO | | | |
| `channel_path` | VARCHAR(255) | NO | | | |
| `expires_at` | TIMESTAMP | YES | MUL | NULL | |
| `created_at` | TIMESTAMP | NO | | CURRENT_TIMESTAMP | |

**Indexes:** `PRIMARY KEY (id)`, `UNIQUE (correlation_id)`, `KEY (execution_id)`, `KEY (expires_at)`

**FK:** `execution_id -> arazzo_executions.id (CASCADE)` — required where platform supports FKs.

---

## Storage Ports That Need Per-Platform Implementation

| Port | Interface | Laravel impl | Drupal impl | Magento impl | Symfony impl |
|---|---|---|---|---|---|
| Definition store | `DefinitionStoreInterface` | ✅ DatabaseDefinitionStore | ❌ | ❌ | ❌ |
| Execution store | `ExecutionStoreInterface` | ✅ DatabaseExecutionStore | ❌ | ❌ | ❌ |
| Definition registry | `DefinitionRegistryInterface` | ✅ DatabaseDefinitionRegistry | ❌ | ❌ | ❌ |
| Execution registry | `ExecutionRegistryInterface` | ✅ DatabaseExecutionRegistry | ❌ | ❌ | ❌ |
| Event ledger | (no interface) | ✅ DatabaseEventLedger | ❌ | ❌ | ❌ |
| Pending correlation registry | `PendingCorrelationRegistryInterface` | ✅ DatabasePendingCorrelationRegistry | ❌ | ❌ | ❌ |
| Hot state store | `StateStoreInterface` | ✅ RedisHotStateStore | ❌ | ❌ | ❌ |
| Lock manager | `LockManagerInterface` | ✅ LaravelRedisLockManager | ❌ | ❌ | ❌ |
| Queue driver | `QueueDriverInterface` | ✅ LaravelQueueDriver | ❌ | ❌ | ❌ |
| **Workflow state repository** | `WorkflowStateRepositoryInterface` | ❌ | ❌ | ❌ | ❌ |
| **Event dispatcher** | `EventDispatcherInterface` (PSR-14) | ✅ IlluminatePsrEventDispatcher | ❌ | ❌ | ❌ |
| **Clock** | `ClockInterface` (PSR-20) | ❌ | ❌ | ❌ | ❌ |
| **Tracer** | `TracerInterface` | ❌ | ❌ | ❌ | ❌ |
| **Logger** | `LoggerInterface` (PSR-3) | ❌ | ❌ | ❌ | ❌ |

**New ports to add per platform:** WorkflowStateRepository, EventDispatcher, Clock, Tracer, Logger

---

## Config Keys Standard (per platform)

Each platform owns its config file but uses the same keys:

| Key | Type | Default | Env var | Platform file |
|---|---|---|---|---|
| `definitions_table` | string | `arazzo_definitions` | — | Laravel: `config/arazzo.php`<br>Drupal: `config/schema`<br>Magento: `etc/config.xml`<br>Symfony: `config/packages/phparazzo.yaml` |
| `executions_table` | string | `arazzo_executions` | — | same |
| `events_table` | string | `arazzo_events` | — | same |
| `pending_correlations_table` | string | `arazzo_pending_correlations` | — | same |
| `state_ttl` | int | `86400` | `ARAZZO_STATE_TTL` | same |
| `retry_ceiling` | int | `10` | `ARAZZO_RETRY_CEILING` | same |
| `webhook_prefix` | string | `api/arazzo` | `ARAZZO_WEBHOOK_PREFIX` | same |
| `strict_schema_validation` | bool | `true` | `ARAZZO_STRICT_SCHEMA_VALIDATION` | same |
| `idempotency.enabled` | bool | `false` | `ARAZZO_IDEMPOTENCY_ENABLED` | same |
| `idempotency.header` | string | `Idempotency-Key` | `ARAZZO_IDEMPOTENCY_HEADER` | same |

---

## Auth for Webhooks (per platform)

| Platform | Mechanism | Where |
|---|---|---|
| Laravel | Route middleware | `middleware('api')` + custom auth middleware |
| Drupal | Route access control + permissions | `mymodule.routing.yml` + `_permission` |
| Magento 2 | ACL + admin authentication | `etc/acl.xml` + `etc/adminhtml/system.xml` |
| Symfony | Firewalls + access_control | `config/packages/security.yaml` |

Each platform's webhook/resume endpoint must be protected behind platform-native auth before production use.


---

## CLI Package — Per-Platform Commands Required

The CLI package (`php-arazzo/arazzo-cli`) is framework-agnostic and uses Symfony Console directly. It provides 5 commands:
- `validate` — Parse and validate an Arazzo document
- `list-workflows` — List workflows in a document
- `explain` — Explain a workflow
- `render` — Render a workflow (Mermaid/Markdown)
- `run` — Execute a workflow

**Each platform needs its own console command wrapper** that extends the platform-native command base class and delegates to the agnostic CLI logic:

| Platform | Console Entry | Native Command Base | Wrapper Location |
|---|---|---|---|
| Laravel | `php artisan` | `Illuminate\Console\Command` | `src/Console/Command/Arazzo*.php` |
| Drupal | `drush` | `Symfony\Component\Console\Command` | `src/Command/Arazzo*.php` |
| Magento 2 | `bin/magento` | `Symfony\Component\Console\Command` | `Console/Command/Arazzo*.php` |
| Symfony | `bin/console` | `Symfony\Component\Console\Command` | `src/Command/Arazzo*.php` |

Each platform CLI command wraps `Alama\Arazzo\Cli\Console\Run\RunExecutor`, `ValidateCommand`, `ListWorkflowsCommand`, `ExplainCommand`, `RenderCommand` and adapts them to the platform's DI container.

---

## Normalized Database Schema (per platform)

The current `arazzo_definitions` table stores the entire document as a `raw_document` JSON blob — this is denormalized and prevents querying individual workflows, steps, or sources. The schema must be normalized:

### Table: `arazzo_definitions` — Document metadata only

| Column | Type | Null | Key | Default | Extra |
|---|---|---|---|---|---|
| `id` | CHAR(26) | NO | PRI | (ULID) | |
| `title` | VARCHAR(255) | NO | | | |
| `version` | VARCHAR(100) | NO | | | |
| `arazzo_spec_version` | VARCHAR(20) | NO | | | |
| `created_at` | TIMESTAMP | NO | | CURRENT_TIMESTAMP | |

**Indexes:** `PRIMARY KEY (id)`

### Table: `arazzo_source_descriptions`

| Column | Type | Null | Key | Default | Extra |
|---|---|---|---|---|---|
| `id` | CHAR(26) | NO | PRI | (ULID) | |
| `definition_id` | CHAR(26) | NO | MUL | | |
| `name` | VARCHAR(255) | NO | | | |
| `type` | VARCHAR(50) | NO | | | |
| `url` | TEXT | NO | | | |
| `scheme` | VARCHAR(50) | NO | | | |

**Indexes:** `PRIMARY KEY (id)`, `KEY (definition_id)`
**FK:** `definition_id -> arazzo_definitions.id (CASCADE)`

### Table: `arazzo_workflows`

| Column | Type | Null | Key | Default | Extra |
|---|---|---|---|---|---|
| `id` | CHAR(26) | NO | PRI | (ULID) | |
| `definition_id` | CHAR(26) | NO | MUL | | |
| `workflow_id` | VARCHAR(255) | NO | | | |
| `summary` | VARCHAR(255) | YES | | | |
| `description` | TEXT | YES | | | |
| `depends_on` | JSON | YES | | | |

**Indexes:** `PRIMARY KEY (id)`, `KEY (definition_id)`
**FK:** `definition_id -> arazzo_definitions.id (CASCADE)`

### Table: `arazzo_workflow_inputs`

| Column | Type | Null | Key | Default | Extra |
|---|---|---|---|---|---|
| `id` | CHAR(26) | NO | PRI | (ULID) | |
| `workflow_id` | CHAR(26) | NO | MUL | | |
| `name` | VARCHAR(255) | NO | | | |
| `schema_json` | JSON | YES | | | |
| `required` | TINYINT(1) | NO | | 0 | |

**Indexes:** `PRIMARY KEY (id)`, `KEY (workflow_id)`
**FK:** `workflow_id -> arazzo_workflows.id (CASCADE)`

### Table: `arazzo_steps`

| Column | Type | Null | Key | Default | Extra |
|---|---|---|---|---|---|
| `id` | CHAR(26) | NO | PRI | (ULID) | |
| `workflow_id` | CHAR(26) | NO | MUL | | |
| `step_id` | VARCHAR(255) | NO | | | |
| `description` | VARCHAR(255) | YES | | | |
| `target_type` | VARCHAR(50) | NO | | | |
| `operation_id` | VARCHAR(255) | YES | | | |
| `operation_path` | VARCHAR(255) | YES | | | |
| `target_workflow_id` | VARCHAR(255) | YES | | | |
| `action` | VARCHAR(50) | YES | | | |
| `channel_path` | VARCHAR(255) | YES | | | |

**Indexes:** `PRIMARY KEY (id)`, `KEY (workflow_id)`
**FK:** `workflow_id -> arazzo_workflows.id (CASCADE)`

### Table: `arazzo_step_parameters`

| Column | Type | Null | Key | Default | Extra |
|---|---|---|---|---|---|
| `id` | CHAR(26) | NO | PRI | (ULID) | |
| `step_id` | CHAR(26) | NO | MUL | | |
| `name` | VARCHAR(255) | NO | | | |
| `in` | VARCHAR(50) | NO | | | |
| `value_json` | JSON | YES | | | |
| `value_mode` | VARCHAR(50) | YES | | | |

**Indexes:** `PRIMARY KEY (id)`, `KEY (step_id)`
**FK:** `step_id -> arazzo_steps.id (CASCADE)`

### Table: `arazzo_step_outputs`

| Column | Type | Null | Key | Default | Extra |
|---|---|---|---|---|---|
| `id` | CHAR(26) | NO | PRI | (ULID) | |
| `step_id` | CHAR(26) | NO | MUL | | |
| `name` | VARCHAR(255) | NO | | | |
| `expression_json` | JSON | YES | | | |

**Indexes:** `PRIMARY KEY (id)`, `KEY (step_id)`
**FK:** `step_id -> arazzo_steps.id (CASCADE)`

### Table: `arazzo_success_criteria`

| Column | Type | Null | Key | Default | Extra |
|---|---|---|---|---|---|
| `id` | CHAR(26) | NO | PRI | (ULID) | |
| `step_id` | CHAR(26) | NO | MUL | | |
| `context` | VARCHAR(255) | YES | | | |
| `condition` | TEXT | NO | | | |
| `type` | VARCHAR(50) | NO | | | |
| `version` | VARCHAR(20) | YES | | | |

**Indexes:** `PRIMARY KEY (id)`, `KEY (step_id)`
**FK:** `step_id -> arazzo_steps.id (CASCADE)`

### Table: `arazzo_workflow_outputs`

| Column | Type | Null | Key | Default | Extra |
|---|---|---|---|---|---|
| `id` | CHAR(26) | NO | PRI | (ULID) | |
| `workflow_id` | CHAR(26) | NO | MUL | | |
| `name` | VARCHAR(255) | NO | | | |
| `expression_json` | JSON | YES | | | |

**Indexes:** `PRIMARY KEY (id)`, `KEY (workflow_id)`
**FK:** `workflow_id -> arazzo_workflows.id (CASCADE)`

### Table: `arazzo_components_inputs`

| Column | Type | Null | Key | Default | Extra |
|---|---|---|---|---|---|
| `id` | CHAR(26) | NO | PRI | (ULID) | |
| `definition_id` | CHAR(26) | NO | MUL | | |
| `name` | VARCHAR(255) | NO | | | |
| `schema_json` | JSON | YES | | | |

**Indexes:** `PRIMARY KEY (id)`, `KEY (definition_id)`
**FK:** `definition_id -> arazzo_definitions.id (CASCADE)`

### Table: `arazzo_components_parameters`

| Column | Type | Null | Key | Default | Extra |
|---|---|---|---|---|---|
| `id` | CHAR(26) | NO | PRI | (ULID) | |
| `definition_id` | CHAR(26) | NO | MUL | | |
| `name` | VARCHAR(255) | NO | | | |
| `value_json` | JSON | YES | | | |

**Indexes:** `PRIMARY KEY (id)`, `KEY (definition_id)`
**FK:** `definition_id -> arazzo_definitions.id (CASCADE)`

### Table: `arazzo_components_success_actions`

| Column | Type | Null | Key | Default | Extra |
|---|---|---|---|---|---|
| `id` | CHAR(26) | NO | PRI | (ULID) | |
| `definition_id` | CHAR(26) | NO | MUL | | |
| `name` | VARCHAR(255) | NO | | | |
| `type_json` | JSON | YES | | | |

**Indexes:** `PRIMARY KEY (id)`, `KEY (definition_id)`
**FK:** `definition_id -> arazzo_definitions.id (CASCADE)`

### Table: `arazzo_components_failure_actions`

| Column | Type | Null | Key | Default | Extra |
|---|---|---|---|---|---|
| `id` | CHAR(26) | NO | PRI | (ULID) | |
| `definition_id` | CHAR(26) | NO | MUL | | |
| `name` | VARCHAR(255) | NO | | | |
| `type_json` | JSON | YES | | | |

**Indexes:** `PRIMARY KEY (id)`, `KEY (definition_id)`
**FK:** `definition_id -> arazzo_definitions.id (CASCADE)`

### Table: `arazzo_components_interactions`

| Column | Type | Null | Key | Default | Extra |
|---|---|---|---|---|---|
| `id` | CHAR(26) | NO | PRI | (ULID) | |
| `definition_id` | CHAR(26) | NO | MUL | | |
| `name` | VARCHAR(255) | NO | | | |
| `type_json` | JSON | YES | | | |

**Indexes:** `PRIMARY KEY (id)`, `KEY (definition_id)`
**FK:** `definition_id -> arazzo_definitions.id (CASCADE)`

---

## ACID Tasks (every platform)

Each platform plan must include these ACID-specific tasks:

| Task | Description |
|---|---|
| **ACID-1** | Replace `insertOrIgnore()` in `markStarted()` with conditional insert that fails on duplicate execution ID |
| **ACID-2** | Wrap `markStarted()` + `saveState()` in a DB transaction |
| **ACID-3** | Wrap `markCompleted()` + Redis state cleanup in a DB transaction with `WHERE status='running'` guard |
| **ACID-4** | Add `ON CONFLICT` / platform-native dedup to `saveCorrelation()` |
| **ACID-5** | Add `SELECT ... FOR UPDATE` (or platform equivalent) to `findCorrelation()` + `consumeCorrelation()` |
| **ACID-6** | Remove exception swallowing from event `append()` — propagate or retry |
| **ACID-7** | Add FK constraints on `events.execution_id` and `pending_correlations.execution_id` (where platform supports FKs) |
| **ACID-8** | Add test verifying concurrent `markCompleted()` calls don't double-complete |
| **ACID-9** | Add test verifying event append failure propagates (not swallowed) |
| **ACID-10** | Add test verifying duplicate correlation ID is handled gracefully |

---

## Schema Normalization Tasks (every platform)

Each platform plan must include these schema normalization tasks:

| Task | Description |
|---|---|
| **NORM-1** | Create normalized tables: `arazzo_source_descriptions`, `arazzo_workflows`, `arazzo_workflow_inputs`, `arazzo_steps`, `arazzo_step_parameters`, `arazzo_step_outputs`, `arazzo_success_criteria`, `arazzo_workflow_outputs`, `arazzo_components_inputs`, `arazzo_components_parameters`, `arazzo_components_success_actions`, `arazzo_components_failure_actions`, `arazzo_components_interactions` |
| **NORM-2** | Update `DefinitionStore` to write to normalized tables instead of `raw_document` JSON blob |
| **NORM-3** | Update `DefinitionRegistry` to load workflows from normalized tables instead of JSON hydration |
| **NORM-4** | Add migration files for all normalized tables (platform-native migration system) |
| **NORM-5** | Add tests verifying normalized queries return correct workflow/step data |

---

## CLI Commands Per Platform Tasks (every platform)

Each platform plan must include these CLI command tasks:

| Task | Description |
|---|---|
| **CLI-1** | Create platform-native command wrapper class extending native command base |
| **CLI-2** | Wire CLI command into platform DI container (service provider / services.yml / di.xml / services.yaml) |
| **CLI-3** | Delegate to agnostic CLI commands: `ValidateCommand`, `ListWorkflowsCommand`, `ExplainCommand`, `RenderCommand`, `RunCommand` |
| **CLI-4** | Add tests verifying CLI commands resolve and execute correctly |

---

## Platform Plan Impacts

Each platform plan (Laravel, Drupal, Magento 2, Symfony) must now include:

1. **WorkflowStateRepositoryInterface** implementation
2. **EventDispatcherInterface** (PSR-14) implementation
3. **ClockInterface** (PSR-20) implementation
4. **TracerInterface** implementation
5. **LoggerInterface** (PSR-3) implementation
6. **Standard config keys** in platform-native config format
7. **Auth middleware** for webhook/resume endpoints
8. All existing storage ports (DefinitionStore, ExecutionStore, etc.)
9. **ACID compliance tasks** (ACID-1 through ACID-10)
10. **Schema normalization tasks** (NORM-1 through NORM-5)
11. **CLI commands per platform tasks** (CLI-1 through CLI-4)

Each platform plan (Laravel, Drupal, Magento 2, Symfony) must now include:

1. **WorkflowStateRepositoryInterface** implementation
2. **EventDispatcherInterface** (PSR-14) implementation
3. **ClockInterface** (PSR-20) implementation
4. **TracerInterface** implementation
5. **LoggerInterface** (PSR-3) implementation
6. **Standard config keys** in platform-native config format
7. **Auth middleware** for webhook/resume endpoints
8. All existing storage ports (DefinitionStore, ExecutionStore, etc.)
9. **ACID compliance tasks** — see below
10. **Schema normalization tasks** — split `raw_document` JSON blob into normalized tables above
11. **CLI commands per platform** — platform-native console commands wrapping agnostic CLI

### ACID Tasks (every platform)

Each platform plan must include these ACID-specific tasks:

| Task | Description |
|---|---|
| **ACID-1** | Replace `insertOrIgnore()` in `markStarted()` with conditional insert that fails on duplicate execution ID |
| **ACID-2** | Wrap `markStarted()` + `saveState()` in a DB transaction |
| **ACID-3** | Wrap `markCompleted()` + Redis state cleanup in a DB transaction with `WHERE status='running'` guard |
| **ACID-4** | Add `ON CONFLICT` / platform-native dedup to `saveCorrelation()` |
| **ACID-5** | Add `SELECT ... FOR UPDATE` (or platform equivalent) to `findCorrelation()` + `consumeCorrelation()` |
| **ACID-6** | Remove exception swallowing from event `append()` — propagate or retry |
| **ACID-7** | Add FK constraints on `events.execution_id` and `pending_correlations.execution_id` (where platform supports FKs) |
| **ACID-8** | Add test verifying concurrent `markCompleted()` calls don't double-complete |
| **ACID-9** | Add test verifying event append failure propagates (not swallowed) |
| **ACID-10** | Add test verifying duplicate correlation ID is handled gracefully |
