<?php

namespace Shared\Domain;

/**
 * 地图可行走网格（碰撞多边形 → 32px 格子 → A*）。
 *
 * ## 为什么需要它
 *
 * 之前的追击是「直线逼近」：怪会直接穿过墙、穿过建筑。玩家一眼就能看出来是假的。
 * 服务端只要保证**下一步不落进不可走格子**，观感就正常了；再叠一层 A* 让它能绕。
 *
 * ## 数据来源
 *
 * `map_collisions.points`（JSON 多边形数组，世界坐标）。地图没有碰撞数据时
 * `hasNav()` 返回 false，调用方退回直线追击 —— 不是所有图都配了墙，硬要寻路反而卡住。
 *
 * ## 为什么是格子不是精确几何
 *
 * 32px 一格、地图 2400×2100 也就 75×66 格（约 5k 格），A* 在这个规模上是微秒级；
 * 精确多边形寻路要写可见图，收益在这个尺度上几乎为零。
 */
final class NavGrid
{
    /**
     * 格子边长。用 16 而不是 32：32 时「空格中心在墙外」的格子仍可能有半个身子压进墙里，
     * 玩家看到的就是贴墙穿模。16 配合下面的**四角保守判定**，怪会离墙站开一点。
     */
    private const CELL = 16;

    /** A* 展开上限：超过就当这条路上不存在，退回直线（避免卡帧） */
    private const MAX_NODES = 4000;

    /** @var array<string, array> mapId → 多边形列表（Infra 读好传进来） */
    private array $polygons;

    /** @var array<string, array{blocked: array<string, bool>, minX: int, minY: int, maxX: int, maxY: int}|null> */
    private array $maps = [];

    /**
     * @param array<string, array> $polygonsByMap mapId → 多边形列表
     */
    public function __construct(array $polygonsByMap)
    {
        $this->polygons = $polygonsByMap;
    }

    /** 这张图有没有配碰撞数据 */
    public function hasNav(string $mapId): bool
    {
        $grid = $this->gridOf($mapId);
        return $grid !== null && count($grid["blocked"]) > 0;
    }

    /** 世界坐标是否落在不可走格子里 */
    public function blocked(string $mapId, int $x, int $y): bool
    {
        $grid = $this->gridOf($mapId);
        if ($grid === null) {
            return false;
        }
        return isset($grid["blocked"][$this->key($x, $y)]);
    }

    /**
     * 从 (fromX,fromY) 朝 (toX,toY) 走一步，返回下一个世界坐标。
     *
     * 没配碰撞 / 已经贴脸 / 找不到路 → null（调用方退回直线）。
     *
     * @return array{0: int, 1: int}|null
     */
    public function step(string $mapId, int $fromX, int $fromY, int $toX, int $toY, float $stepPx): ?array
    {
        if (!$this->hasNav($mapId)) {
            return null;
        }
        $path = $this->path($mapId, $fromX, $fromY, $toX, $toY);
        if ($path === null || count($path) === 0) {
            return null;
        }
        // 沿 path 前进 stepPx：路径点是格子中心，够近就取下一个点
        $remaining = $stepPx;
        $curX = (float) $fromX;
        $curY = (float) $fromY;
        foreach ($path as $node) {
            $tx = (float) $node[0];
            $ty = (float) $node[1];
            $dx = $tx - $curX;
            $dy = $ty - $curY;
            $dist = sqrt($dx * $dx + $dy * $dy);
            if ($dist <= 0.001) {
                continue;
            }
            if ($dist >= $remaining) {
                $curX += $dx / $dist * $remaining;
                $curY += $dy / $dist * $remaining;
                return [(int) round($curX), (int) round($curY)];
            }
            $remaining -= $dist;
            $curX = $tx;
            $curY = $ty;
        }
        return [(int) round($curX), (int) round($curY)];
    }

    /**
     * A*（8 方向，禁止斜穿墙角）。
     *
     * @return array<int, array{0: int, 1: int}>|null 世界坐标点列（不含起点）；null = 走不到
     */
    public function path(string $mapId, int $fromX, int $fromY, int $toX, int $toY): ?array
    {
        $grid = $this->gridOf($mapId);
        if ($grid === null || count($grid["blocked"]) === 0) {
            return null;
        }
        $start = [$this->cellOf($fromX), $this->cellOf($fromY)];
        $goal = [$this->cellOf($toX), $this->cellOf($toY)];
        if ($this->blocked($mapId, $toX, $toY)) {
            return null; // 目标本身不可走（玩家贴在墙里）——交给直线逻辑
        }
        $open = [$this->nodeKey($start[0], $start[1]) => true];
        $came = [];
        $gScore = [$this->nodeKey($start[0], $start[1]) => 0];
        $fScore = [$this->nodeKey($start[0], $start[1]) => $this->heuristic($start, $goal)];
        $expanded = 0;

        while (count($open) > 0 && $expanded < self::MAX_NODES) {
            // 取 f 最小的（节点数很小，线性扫足够；换堆要额外维护一致性）
            $currentKey = "";
            $best = PHP_INT_MAX;
            foreach ($open as $key => $unused) {
                $f = (int) ($fScore[$key] ?? PHP_INT_MAX);
                if ($f < $best) {
                    $best = $f;
                    $currentKey = (string) $key;
                }
            }
            if ($currentKey === "") {
                break;
            }
            $current = $this->keyToCell($currentKey);
            if ($current[0] === $goal[0] && $current[1] === $goal[1]) {
                return $this->reconstruct($came, $currentKey, $goal);
            }
            unset($open[$currentKey]);
            $expanded += 1;
            $baseG = (int) ($gScore[$currentKey] ?? 0);

            for ($dx = -1; $dx <= 1; $dx += 1) {
                for ($dy = -1; $dy <= 1; $dy += 1) {
                    if ($dx === 0 && $dy === 0) {
                        continue;
                    }
                    $nx = $current[0] + $dx;
                    $ny = $current[1] + $dy;
                    $nxWorld = $nx * self::CELL + intdiv(self::CELL, 2);
                    $nyWorld = $ny * self::CELL + intdiv(self::CELL, 2);
                    if (isset($grid["blocked"][$this->key($nxWorld, $nyWorld)])) {
                        continue;
                    }
                    // 斜走不能穿墙角：两侧正交格都得通
                    if ($dx !== 0 && $dy !== 0) {
                        if ($this->blocked($mapId, $nx * self::CELL + intdiv(self::CELL, 2), $current[1] * self::CELL + intdiv(self::CELL, 2))
                            || $this->blocked($mapId, $current[0] * self::CELL + intdiv(self::CELL, 2), $ny * self::CELL + intdiv(self::CELL, 2))) {
                            continue;
                        }
                    }
                    $nk = $this->nodeKey($nx, $ny);
                    $cost = ($dx !== 0 && $dy !== 0) ? 1.4142 : 1.0;
                    $tentative = $baseG + $cost;
                    if ($tentative >= (float) ($gScore[$nk] ?? PHP_INT_MAX)) {
                        continue;
                    }
                    $came[$nk] = $currentKey;
                    $gScore[$nk] = $tentative;
                    $fScore[$nk] = $tentative + $this->heuristic([$nx, $ny], $goal);
                    $open[$nk] = true;
                }
            }
        }
        return null;
    }

    /** @return array<int, array{0: int, 1: int}> */
    private function reconstruct(array $came, string $lastKey, array $goal): array
    {
        $cells = [];
        $key = $lastKey;
        $guard = 0;
        while (isset($came[$key]) && $guard < 10000) {
            $cells[] = $this->keyToCell($key);
            $key = (string) $came[$key];
            $guard += 1;
        }
        $cells = array_reverse($cells);
        $points = [];
        foreach ($cells as $cell) {
            $points[] = [$cell[0] * self::CELL + intdiv(self::CELL, 2), $cell[1] * self::CELL + intdiv(self::CELL, 2)];
        }
        return $points;
    }

    private function heuristic(array $a, array $b): float
    {
        $dx = (float) abs($a[0] - $b[0]);
        $dy = (float) abs($a[1] - $b[1]);
        return ($dx + $dy) + (1.4142 - 2.0) * min($dx, $dy);
    }

    private function cellOf(int $world): int
    {
        return (int) floor($world / self::CELL);
    }

    private function key(int $x, int $y): string
    {
        return $this->cellOf($x) . "," . $this->cellOf($y);
    }

    private function nodeKey(int $cx, int $cy): string
    {
        return $cx . "," . $cy;
    }

    /** @return array{0: int, 1: int} */
    private function keyToCell(string $key): array
    {
        $parts = explode(",", $key);
        return [(int) ($parts[0] ?? 0), (int) ($parts[1] ?? 0)];
    }

    /**
     * 栅格化：把每个多边形 bbox 内的格子按「中心点是否在多边形内」标记。
     *
     * @return array{blocked: array<string, bool>, minX: int, minY: int, maxX: int, maxY: int}|null
     */
    private function gridOf(string $mapId): ?array
    {
        if (array_key_exists($mapId, $this->maps)) {
            return $this->maps[$mapId];
        }
        $rows = $this->polygons[$mapId] ?? [];
        if (count($rows) === 0) {
            $this->maps[$mapId] = null;
            return null;
        }
        $blocked = [];
        $minX = PHP_INT_MAX;
        $minY = PHP_INT_MAX;
        $maxX = PHP_INT_MIN;
        $maxY = PHP_INT_MIN;
        foreach ($rows as $polygon) {
            if (!is_array($polygon) || count($polygon) < 3) {
                continue;
            }
            $xs = [];
            $ys = [];
            foreach ($polygon as $point) {
                if (!is_array($point) || count($point) < 2) {
                    continue 2;
                }
                $xs[] = (float) $point[0];
                $ys[] = (float) $point[1];
            }
            if (count($xs) < 3) {
                continue;
            }
            $pMinX = (int) floor(min($xs));
            $pMaxX = (int) ceil(max($xs));
            $pMinY = (int) floor(min($ys));
            $pMaxY = (int) ceil(max($ys));
            if ($pMinX < $minX) {
                $minX = $pMinX;
            }
            if ($pMinY < $minY) {
                $minY = $pMinY;
            }
            if ($pMaxX > $maxX) {
                $maxX = $pMaxX;
            }
            if ($pMaxY > $maxY) {
                $maxY = $pMaxY;
            }
            $cxStart = (int) floor($pMinX / self::CELL);
            $cxEnd = (int) ceil($pMaxX / self::CELL);
            $cyStart = (int) floor($pMinY / self::CELL);
            $cyEnd = (int) ceil($pMaxY / self::CELL);
            for ($cx = $cxStart; $cx <= $cxEnd; $cx += 1) {
                for ($cy = $cyStart; $cy <= $cyEnd; $cy += 1) {
                    $centerX = $cx * self::CELL + intdiv(self::CELL, 2);
                    $centerY = $cy * self::CELL + intdiv(self::CELL, 2);
                    // 保守判定：格心或**四个角**任一在多边形内就整格不可走
                    $half = intdiv(self::CELL, 2);
                    if ($this->pointInPolygon($centerX, $centerY, $polygon)
                        || $this->pointInPolygon((float) ($centerX - $half), (float) ($centerY - $half), $polygon)
                        || $this->pointInPolygon((float) ($centerX + $half), (float) ($centerY - $half), $polygon)
                        || $this->pointInPolygon((float) ($centerX - $half), (float) ($centerY + $half), $polygon)
                        || $this->pointInPolygon((float) ($centerX + $half), (float) ($centerY + $half), $polygon)) {
                        $blocked[$this->nodeKey($cx, $cy)] = true;
                    }
                }
            }
        }
        if (count($blocked) === 0) {
            $this->maps[$mapId] = null;
            return null;
        }
        $grid = [
            "blocked" => $blocked,
            "minX" => $minX === PHP_INT_MAX ? 0 : $minX,
            "minY" => $minY === PHP_INT_MAX ? 0 : $minY,
            "maxX" => $maxX === PHP_INT_MIN ? 0 : $maxX,
            "maxY" => $maxY === PHP_INT_MIN ? 0 : $maxY,
        ];
        $this->maps[$mapId] = $grid;
        return $grid;
    }

    /** 射线法（点在多边形内） */
    private function pointInPolygon(float $x, float $y, array $polygon): bool
    {
        $inside = false;
        $count = count($polygon);
        $j = $count - 1;
        for ($i = 0; $i < $count; $i += 1) {
            $xi = (float) $polygon[$i][0];
            $yi = (float) $polygon[$i][1];
            $xj = (float) $polygon[$j][0];
            $yj = (float) $polygon[$j][1];
            $intersects = (($yi > $y) !== ($yj > $y))
                && ($x < ($xj - $xi) * ($y - $yi) / ($yj - $yi + 0.0000001) + $xi);
            if ($intersects) {
                $inside = !$inside;
            }
            $j = $i;
        }
        return $inside;
    }
}
