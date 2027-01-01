<?php

namespace ree_jp\lobby;

use pocketmine\block\utils\DyeColor;
use pocketmine\entity\Location;
use pocketmine\entity\object\FireworkRocket;
use pocketmine\item\FireworkRocketExplosion;
use pocketmine\item\FireworkRocketType;
use pocketmine\math\Vector3;
use pocketmine\scheduler\ClosureTask;
use pocketmine\utils\Config;

/**
 * ロビーの空で花火を打ち続ける。config.yml の fireworks: で調整する。
 *
 * spots: に複数の打ち上げ場所を書ける（書かない場合は center/radius/min_y/max_y を使う）。
 */
final class Fireworks
{
    public static function start(LobbyPlugin $plugin): void
    {
        $cfg = $plugin->getConfig();
        if (!(bool)$cfg->getNested("fireworks.enabled", true)) {
            return;
        }
        $interval = max(10, (int)$cfg->getNested("fireworks.interval", 30));
        $plugin->getScheduler()->scheduleRepeatingTask(new ClosureTask(function () use ($plugin, $cfg): void {
            try {
                self::pop($plugin, $cfg);
            } catch (\Throwable $e) {
                // タスク内の例外で鯖を落とさない
                $plugin->getLogger()->warning("花火の打ち上げに失敗: " . $e->getMessage());
            }
        }), $interval);
        $spots = self::spots($cfg);
        $labels = [];
        foreach ($spots as $s) {
            $labels[] = sprintf("(%.1f, %.1f) r=%.0f y=%.0f..%.0f", $s["x"], $s["z"], $s["radius"], $s["min_y"], $s["max_y"]);
        }
        $plugin->getLogger()->info("花火: {$interval} ticks ごと / " . count($spots) . " 箇所 " . implode(" ", $labels));
    }

    /**
     * @return array<int, array{x:float, z:float, radius:float, min_y:float, max_y:float}>
     */
    private static function spots(Config $cfg): array
    {
        $raw = $cfg->getNested("fireworks.spots");
        if (is_array($raw) && count($raw) > 0) {
            $out = [];
            foreach ($raw as $s) {
                if (!is_array($s)) {
                    continue;
                }
                $minY = (float)($s["min_y"] ?? 84);
                $out[] = [
                    "x" => (float)($s["center"]["x"] ?? 0.0),
                    "z" => (float)($s["center"]["z"] ?? 0.0),
                    "radius" => max(1.0, (float)($s["radius"] ?? 20)),
                    "min_y" => $minY,
                    "max_y" => max($minY, (float)($s["max_y"] ?? ($minY + 12))),
                ];
            }
            if (count($out) > 0) {
                return $out;
            }
        }
        // 旧形式（単一スポット）
        $minY = (float)$cfg->getNested("fireworks.min_y", 84);
        return [[
            "x" => (float)$cfg->getNested("fireworks.center.x", 255.5),
            "z" => (float)$cfg->getNested("fireworks.center.z", 256.5),
            "radius" => max(1.0, (float)$cfg->getNested("fireworks.radius", 22)),
            "min_y" => $minY,
            "max_y" => max($minY, (float)$cfg->getNested("fireworks.max_y", 96)),
        ]];
    }

    private static function pop(LobbyPlugin $plugin, Config $cfg): void
    {
        $worldName = (string)$cfg->getNested("fireworks.world", "lobby");
        $world = $plugin->getServer()->getWorldManager()->getWorldByName($worldName);
        if ($world === null) {
            return;
        }
        if ((bool)$cfg->getNested("fireworks.only_with_players", true) && count($world->getPlayers()) === 0) {
            return;
        }

        $spots = self::spots($cfg);
        $spot = $spots[array_rand($spots)];
        $cx = $spot["x"];
        $cz = $spot["z"];
        $radius = $spot["radius"];
        $minY = $spot["min_y"];
        $maxY = $spot["max_y"];

        $flyMin = max(4, (int)$cfg->getNested("fireworks.flight_ticks_min", 14));
        $flyMax = max($flyMin, (int)$cfg->getNested("fireworks.flight_ticks_max", 26));

        $angle = mt_rand() / mt_getrandmax() * 2 * M_PI;
        $distance = sqrt(mt_rand() / mt_getrandmax()) * $radius;
        $x = $cx + cos($angle) * $distance;
        $z = $cz + sin($angle) * $distance;
        $y = $minY + (mt_rand() / mt_getrandmax()) * ($maxY - $minY);

        $world->loadChunk((int)floor($x) >> 4, (int)floor($z) >> 4);

        $palette = DyeColor::cases();
        $colorCount = mt_rand(0, 1) === 0 ? 1 : 2;
        $colors = [];
        for ($i = 0; $i < $colorCount; $i++) {
            $colors[] = $palette[array_rand($palette)];
        }
        $fade = [$palette[array_rand($palette)]];

        $types = FireworkRocketType::cases();
        $explosion = new FireworkRocketExplosion(
            $types[array_rand($types)],
            $colors,
            $fade,
            mt_rand(0, 1) === 1,
            mt_rand(0, 1) === 1
        );

        $rocket = new FireworkRocket(
            new Location($x, $y, $z, $world, mt_rand() / mt_getrandmax() * 360, 0),
            mt_rand($flyMin, $flyMax),
            [$explosion]
        );
        $rocket->setMotion(new Vector3(0, 0.45, 0));
        $rocket->spawnToAll();
    }
}
