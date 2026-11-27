<?php

/**
 * 单元测试入口：不编译、不起服务、不需要网络。
 *
 *     php85 tests/run.php
 *
 * 能这么跑的前提是 `shared/src/Domain/` 不依赖 TSF —— 这就是"Domain 什么都不许 import"
 * 那条规矩换来的东西。一旦 Domain 里出现 `new Db()`，这里就跑不动了。
 *
 * 每个测试文件用 `return true/false` 报告结果，入口只负责汇总。
 * 要测 Service 调度、协议、网络，用冒烟脚本（`tools/*.mjs`，起真进程）。
 */

$files = glob(__DIR__ . "/unit/*Test.php");
if ($files === false) {
    echo "读不到 tests/unit/\n";
    exit(1);
}
if ($files === []) {
    echo "tests/unit/ 下没有 *Test.php\n";
    exit(0);
}

sort($files);
$failed = 0;
$ran = 0;

foreach ($files as $f) {
    echo "== " . basename($f) . " ==" . PHP_EOL;
    // 关进闭包再 require：**被包含的文件与入口共享作用域**，测试文件里的 `$failed`
    // 会直接覆盖入口的计数器（踩过：明明有 FAIL，汇总却写"失败 0"）
    $ok = (static function () use ($f) {
        return require $f;
    })();
    $ran++;
    if ($ok !== true) {
        $failed++;
    }
}

echo PHP_EOL . "运行 " . $ran . " 个文件，失败 " . $failed . PHP_EOL;
exit($failed === 0 ? 0 : 1);
