<?php

namespace ree_jp\lobby;

use pocketmine\block\utils\MobHeadType;
use pocketmine\block\VanillaBlocks;
use pocketmine\entity\effect\EffectInstance;
use pocketmine\entity\effect\VanillaEffects;
use pocketmine\event\block\BlockBreakEvent;
use pocketmine\event\block\BlockBurnEvent;
use pocketmine\event\block\BlockPlaceEvent;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\event\inventory\InventoryTransactionEvent;
use pocketmine\block\BaseSign;
use pocketmine\event\Listener;
use pocketmine\event\server\DataPacketReceiveEvent;
use pocketmine\network\mcpe\protocol\BlockActorDataPacket;
use pocketmine\network\mcpe\protocol\types\CacheableNbt;
use pocketmine\event\player\PlayerInteractEvent;
use pocketmine\event\player\PlayerItemUseEvent;
use pocketmine\event\player\PlayerJoinEvent;
use pocketmine\event\player\PlayerLoginEvent;
use pocketmine\item\Item;
use pocketmine\item\ItemUseResult;
use pocketmine\item\VanillaItems;
use pocketmine\math\Vector3;
use pocketmine\player\Player;
use pocketmine\world\WorldException;

class EventListener implements Listener
{
    /** ロビーの初期地点（ログイン時に飛ばす場所） */
    private const SPAWN_X = 255.5;
    private const SPAWN_Y = 68;
    private const SPAWN_Z = 256.5;

    public function onLogin(PlayerLoginEvent $ev): void
    {
        $p = $ev->getPlayer();
        LobbyPlugin::$store->clearALl($p->getXuid());

        $p->getInventory()->setItem(0, VanillaItems::COMPASS()->setCustomName("サーバーを選択"));
        $p->getInventory()->setItem(1, VanillaItems::BOOK()->setCustomName("最新情報"));
        $p->getInventory()->setItem(2, VanillaItems::PAPER()->setCustomName("オンラインのプレイヤー"));
        $p->getInventory()->setItem(6, VanillaItems::TOTEM()->setCustomName("ロビーに戻る"));
        $p->getInventory()->setItem(7, VanillaBlocks::MOB_HEAD()->setMobHeadType(MobHeadType::PLAYER())->asItem()->setCustomName("フレンド"));
        $p->getInventory()->setItem(8, VanillaItems::NETHER_STAR()->setCustomName("設定"));
        $p->getHungerManager()->setEnabled(false);

        $p->teleport($this->spawnPosition());
    }

    private function spawnPosition(): Vector3
    {
        return new Vector3(self::SPAWN_X + mt_rand(-1, 1), self::SPAWN_Y, self::SPAWN_Z + mt_rand(-1, 1));
    }

    /**
     * ロビーの初期地点へ戻す（別ワールドに居たらロビーのワールドへ移す）。
     */
    private function returnToSpawn(Player $p): void
    {
        $world = $p->getWorld();
        if ($world->getFolderName() !== "lobby") {
            $world = $p->getServer()->getWorldManager()->getDefaultWorld();
        }
        if ($world === null) {
            $p->sendMessage("§cロビーの初期地点に戻れませんでした");
            return;
        }

        try {
            $p->teleport($world->getSafeSpawn($this->spawnPosition()));
            $p->sendMessage("§aロビーの初期地点に戻りました");
        } catch (WorldException) {
            $p->sendMessage("§cロビーの初期地点に戻れませんでした");
        }
    }

    public function onJoin(PlayerJoinEvent $ev): void
    {
        $ev->getPlayer()->getServer()->dispatchCommand($ev->getPlayer(), "exe-p sp-form welcome_info");
    }

    private function reflectionCustomItemName(Item $item): Item
    {
        return $item->setCustomName($item->getName());
    }

    public function onDamage(EntityDamageEvent $ev): void
    {
        if ($ev->getEntity() instanceof Player) {
            switch ($ev->getCause()) {
                /** @noinspection PhpMissingBreakStatementInspection */
                case EntityDamageEvent::CAUSE_VOID:
                    $ev->getEntity()->teleport($ev->getEntity()->getWorld()->getSpawnLocation());
                case EntityDamageEvent::CAUSE_FALL:
                    $ev->setBaseDamage(0);
                    break;

                default:
                    $ev->cancel();
            }
        }
    }

    public function onTouch(PlayerInteractEvent $ev): void
    {
        $this->activeItem($ev->getItem(), $ev->getPlayer());
        if ($ev->getPlayer()->isSurvival()) $ev->cancel();
    }

    public function onUse(PlayerItemUseEvent $ev): void
    {
        $this->activeItem($ev->getItem(), $ev->getPlayer());
    }

    private function activeItem(Item $item, Player $p): void
    {
        if (LobbyPlugin::$store->hasValue($p->getXuid(), "use-item")) return;
        LobbyPlugin::$store->setValue($p->getXuid(), "use-item", 10);

        switch ($item->getTypeId()) {
            case VanillaItems::COMPASS()->getTypeId():
                $p->getServer()->dispatchCommand($p, "exe-p server-select");
                break;
            case VanillaItems::CLOCK()->getTypeId():
                // kept for inventories that still hold the clock the pm5 port used to hand out
                $p->getServer()->dispatchCommand($p, "exe-p server-select");
                break;
            case VanillaItems::BOOK()->getTypeId():
                $p->getServer()->dispatchCommand($p, "exe-p wp-view");
                break;
            case VanillaItems::PAPER()->getTypeId():
                $p->getServer()->dispatchCommand($p, "exe-p list");
                break;
            case VanillaItems::TOTEM()->getTypeId():
                $this->returnToSpawn($p);
                break;
            case VanillaBlocks::MOB_HEAD()->setMobHeadType(MobHeadType::PLAYER())->asItem()->getTypeId():
                $p->sendMessage("実装してない");
                break;
            case VanillaItems::NETHER_STAR()->getTypeId():
                $p->getServer()->dispatchCommand($p, "exe-p setting");
                break;
        }
    }

    public function onBreak(BlockBreakEvent $ev): void
    {
        if ($ev->getPlayer()->isSurvival()) $ev->cancel();
    }

    public function onPlace(BlockPlaceEvent $ev): void
    {
        if ($ev->getPlayer()->isSurvival()) $ev->cancel();
    }

    /**
     * ロビーでの看板の文字書き換えを止める（建築と同じくサバイバルは不可）。
     * クライアントは右クリックで編集UIを開けてしまうので、確定時に来る BlockActorData を落として
     * 元の文字を送り直す。
     * @priority LOWEST
     */
    public function onSignEdit(DataPacketReceiveEvent $ev): void
    {
        $packet = $ev->getPacket();
        if (!($packet instanceof BlockActorDataPacket)) return;
        $player = $ev->getOrigin()->getPlayer();
        if ($player === null || !$player->isSurvival()) return;

        $pos = $packet->blockPosition;
        $world = $player->getWorld();
        if ($pos->getY() < -64 || $pos->getY() > 320) return;
        $block = $world->getBlockAt($pos->getX(), $pos->getY(), $pos->getZ());
        if (!($block instanceof BaseSign)) return;

        $ev->cancel();
        $tile = $world->getTileAt($pos->getX(), $pos->getY(), $pos->getZ());
        if ($tile !== null) {
            $player->getNetworkSession()->sendDataPacket(BlockActorDataPacket::create($pos, new CacheableNbt($tile->saveNbt())));
        }
        $player->sendPopup("§cロビーでは看板を編集できません");
    }

    public function onBurn(BlockBurnEvent $ev): void
    {
        $ev->cancel();
    }

    public function onTransaction(InventoryTransactionEvent $ev): void
    {
        if ($ev->getTransaction()->getSource()->isSurvival()) {
            $ev->cancel();
        }
    }
}
