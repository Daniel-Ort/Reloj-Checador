# Graph Report - Relojchecador  (2026-12-20)

## Corpus Check
- 217 files · ~74,515 words
- Verdict: corpus is large enough that graph structure adds value.
- Unclassified: 21 file(s) not represented in the graph (top: (none) 17, .mmd 1, .example 1)

## Summary
- 1100 nodes · 2171 edges · 122 communities (32 shown, 90 thin omitted)
- Extraction: 98% EXTRACTED · 2% INFERRED · 0% AMBIGUOUS · INFERRED: 34 edges (avg confidence: 0.85)
- Token cost: 0 input · 0 output

## Community Hubs (Navigation)
- Community 0
- Community 1
- Community 3
- Community 4
- Community 5
- Community 6
- Community 7
- Community 8
- Community 9
- Community 10
- Community 11
- Community 13
- Community 14
- Community 15
- Community 16
- Community 17
- Community 18
- Community 19
- Community 20
- Community 21
- Community 22
- Community 23
- Community 24
- Community 25
- Community 26
- Community 27
- Community 28
- Community 29
- Community 30
- Community 31
- Community 32
- Community 33
- Community 34
- Community 35
- Community 36
- Community 37
- Community 38
- Community 39
- Community 40
- Community 41
- Community 42
- Community 43
- Community 44
- Community 45
- Community 46
- Community 47
- Community 48
- Community 49
- Community 50
- Community 51
- Community 52
- Community 53
- Community 54
- Community 55
- Community 56
- Community 57
- Community 58
- Community 59
- Community 60
- Community 61
- Community 63
- Community 64
- Community 65
- Community 66
- Community 68
- Community 69
- Community 70
- Community 72

## God Nodes (most connected - your core abstractions)
1. `User` - 45 edges
2. `TestCase` - 44 edges
3. `Controller` - 35 edges
4. `ControlPlaneAdminTest` - 32 edges
5. `TenantKioskPunchTest` - 32 edges
6. `WeeklyAttendanceCalculatorTest` - 31 edges
7. `TenantAttendanceReportTest` - 26 edges
8. `WeeklyAttendanceCalculator` - 24 edges
9. `Tenant` - 20 edges
10. `PostgreSqlAcidIntegrationTest` - 20 edges

## Surprising Connections (you probably didn't know these)
- `{closure#1}()` --references--> `User`  [EXTRACTED]
  app/Http/Controllers/Auth/NewPasswordController.php → app/Models/User.php
- `GET /dashboard()` --references--> `LoginDestination`  [EXTRACTED]
  routes/web.php → app/Services/LoginDestination.php
- `AdminTenantController` --inherits--> `Controller`  [EXTRACTED]
  app/Http/Controllers/Admin/AdminTenantController.php → app/Http/Controllers/Controller.php
- `AdminUserController` --inherits--> `Controller`  [EXTRACTED]
  app/Http/Controllers/Admin/AdminUserController.php → app/Http/Controllers/Controller.php
- `ConfirmablePasswordController` --inherits--> `Controller`  [EXTRACTED]
  app/Http/Controllers/Auth/ConfirmablePasswordController.php → app/Http/Controllers/Controller.php

## Import Cycles
- None detected.

## Communities (122 total, 90 thin omitted)

### Community 0 - "Community 0"
Cohesion: 0.07
Nodes (11): {closure#1}(), TenantAttendanceAdjustmentController, {closure#1}(), TenantKioskPunchController, AttendanceRecalculationOutbox, {closure#1}(), {closure#3}(), TenantTimezone (+3 more)

### Community 1 - "Community 1"
Cohesion: 0.07
Nodes (16): {closure#1}(), {closure#10}(), {closure#11}(), {closure#12}(), {closure#13}(), {closure#14}(), {closure#16}(), {closure#18}() (+8 more)

### Community 3 - "Community 3"
Cohesion: 0.09
Nodes (8): {closure#1}(), {closure#2}(), {closure#4}(), {closure#5}(), Branch, Employee, Plan, TenantUser

### Community 4 - "Community 4"
Cohesion: 0.12
Nodes (30): {closure#1}(), {closure#10}(), {closure#11}(), {closure#12}(), {closure#13}(), {closure#14}(), {closure#15}(), {closure#16}() (+22 more)

### Community 5 - "Community 5"
Cohesion: 0.08
Nodes (28): devDependencies, alpinejs@^3.4.2, autoprefixer@^10.4.2, concurrently@^10.0.3, laravel-vite-plugin@^3.1, postcss@^8.4.31, tailwindcss@^3.1.0, @tailwindcss/forms@^0.5.2 (+20 more)

### Community 8 - "Community 8"
Cohesion: 0.11
Nodes (8): AdminDashboardController, TenantAttendanceReopenPermissionController, AuthenticatedSessionController, EmailVerificationNotificationController, EmailVerificationPromptController, VerifyEmailController, Controller, TenantBranchController

### Community 9 - "Community 9"
Cohesion: 0.09
Nodes (6): {closure#1}(), {closure#2}(), {closure#3}(), {closure#1}(), {closure#1}(), {closure#2}()

### Community 10 - "Community 10"
Cohesion: 0.14
Nodes (5): AdminTenantController, {closure#1}(), {closure#2}(), TenantRequest, Tenant

### Community 13 - "Community 13"
Cohesion: 0.14
Nodes (21): addAdjustmentColumns(), addAttendanceColumns(), addForeignKey(), addPostgresConstraints(), addSqliteAdjustmentTriggers(), addSqliteLockTriggers(), addSqliteRemainderTriggers(), addSqliteSettingsTriggers() (+13 more)

### Community 15 - "Community 15"
Cohesion: 0.15
Nodes (7): AdminPanelSchemaTest, PasswordConfirmationTest, PasswordUpdateTest, RegistrationTest, CentralSchemaMigrationTest, ExampleTest, TestCase

### Community 16 - "Community 16"
Cohesion: 0.13
Nodes (5): {closure#1}(), {closure#2}(), User, {closure#1}(), PlanLimitService

### Community 17 - "Community 17"
Cohesion: 0.15
Nodes (4): AdminUserController, TenantEmployeeController, AppLayout, GuestLayout

### Community 18 - "Community 18"
Cohesion: 0.15
Nodes (6): EnsureActiveUser, EnsureSuperAdmin, ResolveTenantContext, {closure#1}(), {closure#2}(), {closure#3}()

### Community 21 - "Community 21"
Cohesion: 0.18
Nodes (4): NewPasswordController, ProfileController, TenantAccessController, TenantWorkspaceController

### Community 26 - "Community 26"
Cohesion: 0.15
Nodes (14): addEmployeeColumn(), addPostgresConstraints(), addPostgresForeignKey(), addSqliteConstraints(), addSqliteForeignKey(), backfillLegacyEmployees(), createIndexes(), createOrExtendBranches() (+6 more)

### Community 27 - "Community 27"
Cohesion: 0.19
Nodes (4): DatabaseSeeder, LocalDemoSeeder, SuperAdminSeeder, TenantDatabaseSeeder

### Community 30 - "Community 30"
Cohesion: 0.17
Nodes (3): ConfirmablePasswordController, PasswordController, PasswordResetLinkController

### Community 31 - "Community 31"
Cohesion: 0.21
Nodes (10): addPostgresConstraints(), {closure#1}(), {closure#2}(), {closure#3}(), {closure#4}(), {closure#5}(), {closure#6}(), createPostgresPunchImmutabilityTrigger() (+2 more)

### Community 33 - "Community 33"
Cohesion: 0.24
Nodes (8): {closure#1}(), {closure#2}(), {closure#3}(), {closure#4}(), {closure#5}(), {closure#6}(), {closure#7}(), {closure#9}()

### Community 36 - "Community 36"
Cohesion: 0.20
Nodes (10): require-dev, fakerphp/faker, laravel/boost, laravel/breeze, laravel/pail, laravel/pao, laravel/pint, mockery/mockery (+2 more)

### Community 37 - "Community 37"
Cohesion: 0.20
Nodes (6): {closure#1}(), {closure#2}(), {closure#3}(), {closure#4}(), {closure#5}(), {closure#7}()

### Community 40 - "Community 40"
Cohesion: 0.22
Nodes (8): description, keywords, license, minimum-stability, name, prefer-stable, $schema, type

### Community 41 - "Community 41"
Cohesion: 0.22
Nodes (9): scripts, dev, post-autoload-dump, post-create-project-cmd, post-root-package-install, post-update-cmd, pre-package-uninstall, setup (+1 more)

### Community 46 - "Community 46"
Cohesion: 0.29
Nodes (6): addPostgresConstraints(), {closure#1}(), {closure#2}(), {closure#3}(), {closure#4}(), up()

### Community 49 - "Community 49"
Cohesion: 0.29
Nodes (7): pestphp/pest-plugin, php-http/discovery, config, allow-plugins, optimize-autoloader, preferred-install, sort-packages

### Community 57 - "Community 57"
Cohesion: 0.33
Nodes (3): {closure#1}(), {closure#2}(), {closure#3}()

### Community 58 - "Community 58"
Cohesion: 0.33
Nodes (3): {closure#1}(), {closure#2}(), {closure#3}()

### Community 61 - "Community 61"
Cohesion: 0.40
Nodes (5): autoload, psr-4, App\\, Database\\Factories\\, Database\\Seeders\\

### Community 64 - "Community 64"
Cohesion: 0.50
Nodes (4): require, laravel/framework, laravel/tinker, php

### Community 66 - "Community 66"
Cohesion: 0.50
Nodes (3): profile.partials.delete-user-form, profile.partials.update-password-form, profile.partials.update-profile-information-form

### Community 68 - "Community 68"
Cohesion: 0.67
Nodes (3): autoload-dev, psr-4, Tests\\

### Community 69 - "Community 69"
Cohesion: 0.67
Nodes (3): extra, laravel, dont-discover

## Knowledge Gaps
- **5 isolated node(s):** `php`, `layouts.navigation`, `profile.partials.update-profile-information-form`, `profile.partials.update-password-form`, `profile.partials.delete-user-form`
  These have ≤1 connection - possible missing edges. (Counts symbols only; 356 node(s) total have ≤1 connection when file, concept and rationale nodes are included.)
- **90 thin communities (<3 nodes) omitted from report** — run `graphify query` to explore isolated nodes.

## Suggested Questions
_Questions this graph is uniquely positioned to answer:_

- **Why does `User` connect `Community 16` to `Community 6`, `Community 7`, `Community 9`, `Community 10`, `Community 14`, `Community 15`, `Community 17`, `Community 19`, `Community 22`, `Community 23`, `Community 24`, `Community 25`, `Community 27`, `Community 29`, `Community 32`, `Community 33`, `Community 39`, `Community 47`, `Community 50`, `Community 51`, `Community 52`, `Community 71`?**
  _High betweenness centrality (0.127) - this node is a cross-community bridge._
- **What connects `php`, `layouts.navigation`, `profile.partials.update-profile-information-form` to the rest of the system?**
  _5 weakly-connected nodes found - possible missing edges._
- **Should `Community 0` be split into smaller, more focused modules?**
  _Cohesion score 0.07231638418079096 - nodes in this community are weakly interconnected._
- **Why does `TestCase` connect `Community 15` to `Community 2`, `Community 6`, `Community 7`, `Community 9`, `Community 11`, `Community 12`, `Community 14`, `Community 20`, `Community 23`, `Community 24`, `Community 28`, `Community 29`, `Community 32`, `Community 33`, `Community 38`, `Community 47`, `Community 51`, `Community 52`, `Community 59`, `Community 71`?**
  _High betweenness centrality (0.108) - this node is a cross-community bridge._
- **Should `Community 1` be split into smaller, more focused modules?**
  _Cohesion score 0.06857142857142857 - nodes in this community are weakly interconnected._
- **Why does `ControlPlaneAdminTest` connect `Community 6` to `Community 15`, `Community 24`, `Community 32`?**
  _High betweenness centrality (0.046) - this node is a cross-community bridge._
- **Should `Community 2` be split into smaller, more focused modules?**
  _Cohesion score 0.05405405405405406 - nodes in this community are weakly interconnected._