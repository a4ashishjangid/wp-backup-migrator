# WBM v0.0.2 isolated verification report

Isolated WordPress 7.2 copy + throwaway MariaDB 10.6.5 database; per-suite DB reset; outbound HTTP/mail blocked. Run via wp-cli eval-file.

## php8.3.22
```
test-v002-phase1 rc=0 pass=41 fail=0 | SUMMARY: 41 passed, 0 failed
test-v002-phase2 rc=0 pass=31 fail=0 | SUMMARY: 31 passed, 0 failed
test-v002-phase3 rc=0 pass=19 fail=0 | SUMMARY: 19 passed, 0 failed
test-v002-phase4 rc=0 pass=18 fail=0 | SUMMARY: 18 passed, 0 failed
test-v002-phase5 rc=0 pass=14 fail=0 | SUMMARY: 14 passed, 0 failed
test-v002-phase6 rc=0 pass=19 fail=0 | SUMMARY: 19 passed, 0 failed
test-v002-wpconfig rc=0 pass=19 fail=0 | SUMMARY: 19 passed, 0 failed
test-v002-wpconfig-db rc=0 pass=10 fail=0 | SUMMARY: 10 passed, 0 failed
test-batch-1 rc=0 |  Summary: 20 Passed, 0 Failed
test-batch-2 rc=0 |  Summary: 56 Passed, 0 Failed
test-batch-3 rc=0 |  Summary: 64 Passed, 0 Failed
test-batch-4 rc=0 |  Summary: 62 Passed, 0 Failed
test-batch-5 rc=0 |  Summary: 52 Passed, 0 Failed
test-batch-6 rc=0 | Passed: 75
test-batch-7 rc=0 | Passed: 68
test-batch-8 rc=0 | Passed: 85
test-batch-9 rc=0 | Passed: 91
test-batch-9-safety-verification rc=0 | Passed: 71
test-batch-11 rc=0 | Passed: 82
test-batch-12 rc=0 | Passed: 109
test-wbma-archive rc=0 |  Summary: 29 Passed, 0 Failed
```

## php7.4.26
```
test-v002-phase1 rc=0 pass=41 fail=0 | SUMMARY: 41 passed, 0 failed
test-v002-phase2 rc=0 pass=31 fail=0 | SUMMARY: 31 passed, 0 failed
test-v002-phase3 rc=0 pass=19 fail=0 | SUMMARY: 19 passed, 0 failed
test-v002-phase4 rc=0 pass=18 fail=0 | SUMMARY: 18 passed, 0 failed
test-v002-phase5 rc=0 pass=14 fail=0 | SUMMARY: 14 passed, 0 failed
test-v002-phase6 rc=0 pass=19 fail=0 | SUMMARY: 19 passed, 0 failed
test-v002-wpconfig rc=0 pass=19 fail=0 | SUMMARY: 19 passed, 0 failed
test-v002-wpconfig-db rc=0 pass=10 fail=0 | SUMMARY: 10 passed, 0 failed
test-batch-1 rc=0 |  Summary: 20 Passed, 0 Failed
test-batch-2 rc=0 |  Summary: 56 Passed, 0 Failed
test-batch-3 rc=0 |  Summary: 64 Passed, 0 Failed
test-batch-4 rc=0 |  Summary: 62 Passed, 0 Failed
test-batch-5 rc=0 |  Summary: 52 Passed, 0 Failed
test-batch-6 rc=0 | Passed: 75
test-batch-7 rc=0 | Passed: 68
test-batch-8 rc=0 | Passed: 85
test-batch-9 rc=0 | Passed: 91
test-batch-9-safety-verification rc=0 | Passed: 71
test-batch-11 rc=0 | Passed: 82
test-batch-12 rc=0 | Passed: 109
test-wbma-archive rc=0 |  Summary: 29 Passed, 0 Failed
```

Note: all suites exit code 0 on both PHP versions.
