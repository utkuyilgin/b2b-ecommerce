#!/usr/bin/env python3
"""make queue-status icin RabbitMQ queue tablosu.

Gösterilen sütunlar:
  Ready       — şu an kuyrukta bekleyen (işlenmemiş) mesaj
  Unacked     — worker'ın aldığı ama henüz ACK vermediği mesaj
  Total       — Ready + Unacked
  Consumers   — bağlı consumer sayısı (basic_consume; basic_get kullananlar 0 görünür)
  Ever Pub    — container açılışından bu yana toplam yayınlanan mesaj sayısı
  Ever Ack    — toplam başarıyla işlenen mesaj sayısı
  Pub/s       — son 60s publish hızı (mesaj/saniye)
  Ack/s       — son 60s ack hızı (mesaj/saniye)

NOT: vladimir-yuldashev/laravel-queue-rabbitmq paketi basic_get (pull) kullanır.
     Bu nedenle Consumers sütunu her zaman 0 görünür; bu NORMALDIR.
     Mesaj akışını Ever Pub / Ever Ack ve Pub/s sütunlarından takip edin.
"""
import json
import sys

data = sys.stdin.read()
if not data.strip():
    print("  (RabbitMQ cevap vermedi — container calisiyor mu?)")
    sys.exit(1)

qs = json.loads(data)

if not qs:
    print("  (queue yok)")
    sys.exit(0)

# Başlık
print()
print("  {:<26} {:>6} {:>8} {:>7} {:>9} {:>9} {:>7} {:>6}".format(
    "Queue", "Ready", "Unacked", "Total", "EverPub", "EverAck", "Pub/s", "Ack/s"
))
print("  " + "─" * 82)

total_ready = total_pub = total_ack = 0

for q in sorted(qs, key=lambda x: x["name"]):
    name    = q["name"]
    ready   = q.get("messages_ready", 0)
    unacked = q.get("messages_unacknowledged", 0)
    total   = q.get("messages", 0)
    stats   = q.get("message_stats", {})
    pub     = stats.get("publish", 0)
    ack     = stats.get("ack", 0)
    pub_r   = stats.get("publish_details", {}).get("rate", 0.0)
    ack_r   = stats.get("ack_details",     {}).get("rate", 0.0)

    # Durum ikonu
    if name == "failed.queue" and total > 0:
        icon = "❌"
    elif pub_r > 0 or ack_r > 0:
        icon = "🔄"
    elif pub > 0:
        icon = "✅"
    else:
        icon = "⬜"

    total_ready += ready
    total_pub   += pub
    total_ack   += ack

    print("  {} {:<24} {:>6} {:>8} {:>7} {:>9} {:>9} {:>7.2f} {:>6.2f}".format(
        icon, name, ready, unacked, total, pub, ack, pub_r, ack_r
    ))

print("  " + "─" * 82)
print("  {:<26} {:>6}           {:>9} {:>9}".format(
    "TOPLAM", total_ready, total_pub, total_ack
))
print()
print("  💡 Consumers=0 normaldir (basic_get/pull modu). Akışı EverPub/EverAck'ten takip edin.")
print("  💡 Smoke test sirasinda 'make queue-status' tekrar calistirin — EverPub artiyorsa calisiyordur.")
print()

sys.stdout.flush()
