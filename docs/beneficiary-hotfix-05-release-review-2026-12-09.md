# BENEFICIARY-HOTFIX.05 — Isolated release candidate

**ISOLATED — READY FOR OPERATOR VERIFICATION.** Đã tách approved source khỏi
combined HOTFIX.02/.03/.04D worktree. Candidate chưa chạy tests, chưa deploy.
Technical Lead cung cấp Production preflight PASS cho cả 19/21 và artifact hashes
khớp HOTFIX.04D; historical evidence blocker được coi là đã giải quyết theo bằng
chứng bàn giao đó. Codex không truy cập hoặc chạy lại preflight trên Production.

## A. Candidate và exact baseline

- Candidate: `/home/dtd1201/projects/nium-beneficiary-hotfix-release-20261209`.
- Baseline HEAD: `9ac25209ac5c138a45970951d09b5603f15b7225`.
- Candidate là clone độc lập, detached HEAD tại exact baseline; không dùng shared
  object alternates hoặc hardlinks, không thêm linked worktree vào source repository.
- Candidate directory chưa tồn tại trước khi tạo. Không overwrite directory cũ.
- Không tạo commit, không push, không đổi existing source branches.
- Mọi changed/new code file trong candidate được liệt kê tại B/C. Báo cáo này là
  file documentation thứ bảy trong working diff, không phải runtime/test source.

## B. Runtime manifest — đúng bốn files

| Path relative candidate | Source/hunks đã đưa vào |
| --- | --- |
| `app/Services/Nium/NiumReceivingAccountIdentity.php` | NEW, toàn bộ approved HOTFIX.03 file, byte-identical/hash-identical. |
| `app/Services/Nium/NiumBeneficiaryCreateIdentity.php` | NEW, toàn bộ approved HOTFIX.04D file, byte-identical/hash-identical; không sửa historical verifier. |
| `app/Services/Integrations/BeneficiaryOperationService.php` | Chỉ identity import; scoped candidate admission trong create/claim; encrypted identity reservation; receipt merge trong accepted-result staging và static write; final actual-payload/scope authorization; scoped unresolved-create query gồm preflight create-on-update fencing. |
| `app/Services/Nium/NiumBeneficiaryService.php` | Chỉ `createValidatedBeneficiary`: actual payload/scope authorization và pinned client/customer POST path. |

Operation-service methods có changes: `create`, `claim`, `dispatch`, `write`,
`beginMutation`, `assertNoUnresolvedCreate`. Trong `dispatch`, chỉ thay accepted
receipt assignment thành merge. Toàn bộ failure/catch body giữ đúng baseline.
`applyRecorded()` nguyên baseline, không extraction; adapter DELETE nguyên baseline.
Owner/provider/beneficiary/operation fencing hiện có được giữ.

## C. Verification manifest — đúng hai files

| Path | Verification source |
| --- | --- |
| `tests/Unit/NiumReceivingAccountIdentityTest.php` | NEW, byte-identical approved identity unit file. |
| `tests/Feature/BeneficiaryOperationSafetyTest.php` | Baseline tests + selected scoped/historical/concurrency/lifecycle hunks HOTFIX.03/.04D; giữ AuditLog import và historical projector/verifier fixtures. |

Giữ 33 baseline methods byte-for-byte, bao gồm helpers/data providers. Một baseline
old-payload-hash test đổi tên/expectation từ blocking independent-looking account
sang blocking same-account retry với nonidentity email edit. Thêm 13 feature test
methods cùng required data providers/helpers; không copy recovery-only methods.

Selected acceptance coverage hiện có trong candidate:

- `test_ambiguous_hk_usd_swift_account_a_allows_independent_bank_account_b_without_altering_a`:
  legacy/new reservation × B LOCAL/SWIFT; B thành công với một POST; A ambiguous,
  operation/receipt/request identity/generation/lock và encrypted evidence giữ nguyên.
- `test_legacy_customer_history_allows_independent_b_after_post_claim_account_sync_without_altering_a`:
  legacy account metadata/status sync sau claim vẫn admit independent B.
- `test_name_address_and_account_aliases_cannot_bypass_unresolved_receiving_account`
  và adjusted old-hash test: exact retry/nonidentity/format/leading-zero/BIC aliases
  không bypass protection.
- `test_independent_looking_account_fails_closed_when_original_identity_evidence_is_missing_or_invalid`
  và `test_legacy_history_missing_changed_or_conflicting_customer_never_admits_a_duplicate`:
  thiếu/corrupt/mismatched evidence, customer/history/account changes fail closed.
- `test_effective_request_override_and_final_authorization_use_the_scoped_identity`:
  actual effective instructions quyết định conflict.
- Existing same-account PostgreSQL races/retries và
  `test_concurrent_independent_accounts_are_both_admitted_in_real_postgres_sessions`.
- Create-on-update prepared candidate, null/empty/whitespace external ID, preflight
  fencing/race; registered update không chặn unrelated create.
- Existing lifecycle/ownership/validation/legacy-adapter/accepted-result tests và
  `test_registered_beneficiary_remains_manageable_while_another_create_is_ambiguous`.

Baseline ambiguous-response data provider, failure diagnostic assertions và
preflight validation test giữ nguyên baseline. Không đưa HOTFIX.02 response-matrix,
recovery assertions hoặc diagnostic-only assertions vào. Existing baseline
`safeDiagnostic['http_status']` assertion vẫn giữ vì đã tồn tại trước HOTFIX.02.

## D. HOTFIX.02 hunks đã exclude

Không có recovery command mới, recovery audit constant/methods, operation-service
recovery AuditLog/write-exception imports, failure diagnostic receipt write,
baseline advancement hoặc `applyRecordedLocked` extraction.

Không có DELETE request-ID changes. `NiumService.php` và
`NiumBeneficiaryWriteException.php` byte-identical baseline; không có
`deleteWithRequestId` addition. Recovery-only helpers/assertions/command tests và
`NiumBeneficiaryWriteExceptionTest.php` mới không có trong candidate.

AuditLog dùng trong approved historical identity verifier/fixtures được giữ;
không nhầm với recovery audit infrastructure đã exclude. Compatibility read của
`claim_baseline_hash` bên trong frozen approved identity file được giữ nguyên;
candidate không ghi/advance baseline field này.

Không copy HOTFIX.02/.03/.04D reports hoặc standalone Production preflight helper
vào candidate. Không migration/config/dependency/frontend/Manual KYC/financial/
payment-routing/Dynamic Payout changes. Baseline dynamic files vẫn tồn tại nguyên
trạng; pure `ExactProviderJson` là unchanged baseline dependency của verifier.

## E. Runtime SHA-256 manifest

```text
701486d8775aeb10b88e467e8a05eb1c37f2c1b1fae2ee2844e266ee6e0a5dc2  app/Services/Nium/NiumReceivingAccountIdentity.php
7cc997e15f309635e01c77af42765759995ab010bb9daa74c904df97d54e82e9  app/Services/Nium/NiumBeneficiaryCreateIdentity.php
d976b920435273bd984e0a7c5dd8b788cce226fe7166e784c1ea5cd9df50f020  app/Services/Integrations/BeneficiaryOperationService.php
1ff75aea1e22846d107057c95176938774c237ada73eb7fd9bc6ae2f3f3de11e  app/Services/Nium/NiumBeneficiaryService.php
```

Verification source SHA-256:

```text
bf0ec2c93c33e4aafc53836a19c795d8b47b2d8bd4751b727418e911e865a381  tests/Unit/NiumReceivingAccountIdentityTest.php
2382882e28bd693a735e3f8421001490eff72872a1a6f97571f5723e4a9d2573  tests/Feature/BeneficiaryOperationSafetyTest.php
```

## F. Static verification results

| Check | Result |
| --- | --- |
| HEAD/detached state | Exact baseline, detached; không có release commit mới. |
| Changed/new runtime source | Đúng bốn paths tại B, không có runtime path khác. |
| Changed/new verification source | Đúng hai paths tại C. |
| Approved identity hashes | Cả hai khớp exact required SHA-256. |
| Baseline accepted-result application | `applyRecorded()` byte-identical; dispatch failure/catch byte-identical. Accepted receipt merge là thay đổi duy nhất trong dispatch. |
| Baseline DELETE | `performDeleteBeneficiary()` byte-identical; adapter chỉ đổi create method. |
| Baseline feature methods | Giữ nguyên mọi method ngoại trừ old-hash expectation đã nêu; không có recovery-only APIs/assertions. |
| Imports/data providers | App/Tests imports của sáu files resolve tới source files hiện có; mọi declared DataProvider có method tương ứng. Đây là source inspection, không phải runtime container resolution. |
| Dependencies | Existing receipt encryption, evidence models/store, audit projector/state contracts, owner locks, parser, offline guard/race harness và lockfile có trong baseline. Không cần source file mới ngoài manifest. |
| PHP syntax | `php -l` cả sáu PHP files không có syntax errors. |
| Whitespace | `git diff --check` và check new files không có whitespace errors. |
| Tests/build/migrations/dependency install | Không chạy. Candidate chưa có vendor từ việc clone; Operator chuẩn bị theo H. |

Sáu PHP files gồm ba tracked modifications và ba untracked additions; không stage
hoặc commit. `git diff` thông thường không tự hiển thị nội dung untracked additions,
nên review cần kết hợp `git status --short` và manifest/hash ở trên. File report
này là documentation addition duy nhất ngoài sáu code paths.

## G. Original worktree preservation

Original source vẫn ở
`/home/dtd1201/projects/api_origin_wallet_production_sync_20261209`, branch
`release/nium-production-20261209`, HEAD nguyên baseline, dirty manifest nguyên
15 files. Đã snapshot và đối chiếu content/mode/symlink của toàn bộ **1.093 files**
trong source worktree, bao gồm ignored files; Git administrative directory được
đối chiếu riêng qua HEAD, branch, refs và index SHA-256. Tất cả giữ nguyên.

Aggregate source snapshot digest trước/sau:
`8aebd9b288eeeb486d2783ad62af1062bfc521efe9928e2f3805dc18663938ab`.
Không đưa báo cáo này hoặc artifacts mới vào source worktree. Không reset/revert/
stash/checkout source; checkout detached chỉ xảy ra trong clone candidate mới.

## H. Exact Operator handoff commands — CHƯA THỰC THI

Chạy trong chính isolated candidate, trên local disposable PostgreSQL. Không dùng
Production credentials hoặc database cho các commands này. Feature harness sẽ
drop/recreate `public` schema và chạy test migrations trong allowlisted DB; role
test cần sở hữu schema và quyền CREATE trong database disposable. Baseline test
guard kiểm tra exact database, loopback host, testing environment và schema trước
khi reset. Đây là Operator test phase, không phải Production preflight/recovery.

**1. Dependencies.** Cài đúng composer.lock, có dev dependencies cho PHPUnit;
không dùng composer update hoặc composer setup. `--no-scripts` bỏ qua hooks/setup.

```bash
cd /home/dtd1201/projects/nium-beneficiary-hotfix-release-20261209
composer install --no-interaction --prefer-dist --no-scripts
composer check-platform-reqs
```

Nếu dependency-complete vendor đã chuẩn bị đúng lockfile thì không cần cài lại.
Không copy vendor/config cache/.env từ Production để kiểm thử.

**2. Disposable environment.** Dùng một shell riêng cho test session này. Các
environment overrides chỉ áp dụng test process, không sửa repository config.

```bash
export APP_ENV=testing
export APP_KEY='base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA='
export DB_CONNECTION=pgsql DB_HOST=127.0.0.1 DB_PORT=5432
export DB_DATABASE=origin_wallet_auto02b_test DB_URL=
export APP_CONFIG_CACHE="$PWD/storage/framework/testing/hotfix05-no-config-cache.php"
read -r -p 'Disposable PostgreSQL role: ' DB_USERNAME
read -r -s -p 'Disposable PostgreSQL password: ' DB_PASSWORD
printf '\n'
export DB_USERNAME DB_PASSWORD
php <<'PHP'
<?php
try {
    foreach (['pdo_pgsql', 'pcntl', 'posix'] as $extension) {
        if (! extension_loaded($extension)) throw new RuntimeException('PHP_TEST_EXTENSIONS_MISSING');
    }
    if (getenv('APP_ENV') !== 'testing' || getenv('DB_CONNECTION') !== 'pgsql'
        || getenv('DB_HOST') !== '127.0.0.1' || getenv('DB_PORT') !== '5432'
        || getenv('DB_DATABASE') !== 'origin_wallet_auto02b_test' || getenv('DB_URL') !== ''
        || ! getenv('DB_USERNAME') || is_file(getenv('APP_CONFIG_CACHE'))) {
        throw new RuntimeException('DISPOSABLE_TEST_CONFIG_INVALID');
    }
    $pdo = new PDO('pgsql:host=127.0.0.1;port=5432;dbname=origin_wallet_auto02b_test',
        getenv('DB_USERNAME'), getenv('DB_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->beginTransaction();
    $pdo->exec('SET TRANSACTION READ ONLY');
    $pdo->exec('SET LOCAL search_path TO public');
    $row = $pdo->query("SELECT current_database() AS database_name, current_schema() AS schema_name,
        inet_server_addr()::text AS server_address,
        pg_has_role(current_user, nspowner, 'USAGE') AS schema_owner,
        has_database_privilege(current_database(), 'CREATE') AS can_create
        FROM pg_namespace WHERE nspname = 'public'")->fetch(PDO::FETCH_ASSOC);
    $pdo->rollBack();
    if (! is_array($row) || $row['database_name'] !== 'origin_wallet_auto02b_test'
        || $row['schema_name'] !== 'public' || $row['server_address'] !== '127.0.0.1'
        || ! in_array($row['schema_owner'], [true, 1, '1', 't'], true)
        || ! in_array($row['can_create'], [true, 1, '1', 't'], true)) {
        throw new RuntimeException('DISPOSABLE_DB_IDENTITY_OR_PRIVILEGES_INVALID');
    }
    echo "DISPOSABLE_DB_PASS\n";
} catch (Throwable $exception) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    $reason = in_array($exception->getMessage(), ['PHP_TEST_EXTENSIONS_MISSING',
        'DISPOSABLE_TEST_CONFIG_INVALID', 'DISPOSABLE_DB_IDENTITY_OR_PRIVILEGES_INVALID'], true)
        ? $exception->getMessage() : 'DISPOSABLE_DB_UNAVAILABLE';
    echo "DISPOSABLE_DB_FAIL ".$reason."\n";
    exit(1);
}
PHP
```

Chỉ tiếp tục khi `DISPOSABLE_DB_PASS`. Command kiểm tra environment dùng SELECT và
read-only transaction, không tạo schema/database hoặc sửa credentials. Nó không
thay thế test harness guard trên application connection. `composer check-platform-reqs`
kiểm tra các PHP extensions khác mà framework/PHPUnit cần. Nếu database/role chưa
được provision, Operator cần chuẩn bị riêng exact disposable DB này rồi kiểm tra lại.

**3. Receiving-account identity unit suite — một lần.**

```bash
php vendor/bin/phpunit --bootstrap tests/nium-transfer-offline-bootstrap.php \
  --fail-on-warning --fail-on-risky --fail-on-skipped \
  tests/Unit/NiumReceivingAccountIdentityTest.php
```

**4–5. Targeted scoped/historical/concurrency và existing lifecycle compatibility —
một lần cùng feature class.** Candidate đã loại recovery/diagnostic-only additions,
nên chạy chính beneficiary safety file này bao phủ cả hai nhóm mà không lặp suite:

```bash
php vendor/bin/phpunit --bootstrap tests/nium-transfer-offline-bootstrap.php \
  --fail-on-warning --fail-on-risky --fail-on-skipped \
  tests/Feature/BeneficiaryOperationSafetyTest.php
```

Giữ test environment đã export ở bước 2 cho cả hai invocations. Offline bootstrap
chặn HTTP ngoài mocks. Không cần chạy toàn bộ Dynamic Payout hoặc application test
suite. Nếu có failure, giữ stdout/exit status và race artifacts do harness cung cấp
để review; không tự sửa approved identity files hoặc unlock incident operations.
Operator test results cần đi kèm candidate runtime hashes ở E trước release review.

## I. Remaining blockers

Không còn blocker về source isolation hoặc historical evidence theo Production
PASS do Technical Lead cung cấp. Hai approved identity files chưa thay đổi sau
preflight, SHA-256 giữ đúng yêu cầu. Không mở rộng contract/verifier/recovery/
diagnostics trong HOTFIX.05.

Candidate vẫn cần dependency-complete local environment và Operator thực thi hai
test suites ở H. Chưa có bằng chứng tests pass trên candidate này. Tests/verification
là bước tiếp theo trước release approval/deploy; không có migration/config/frontend
change mới hoặc Production recovery prerequisite.

## J. Final verdict

**ISOLATED — READY FOR OPERATOR VERIFICATION.** Candidate có đúng bốn approved
runtime files, hai approved verification files và báo cáo này. Static checks sạch,
source worktree được bảo toàn. Không chạy tests/builds/migrations, cài dependencies,
truy cập VPS/Production DB/Nium API, recovery 19/21, commit/push, restart hoặc deploy.
