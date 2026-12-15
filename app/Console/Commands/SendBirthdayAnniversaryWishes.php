<?php

namespace App\Console\Commands;

use App\Models\Lead;
use App\Models\LeadFollowUp;
use App\Models\WishSetting;
use App\Services\WhatsAppService;
use Illuminate\Console\Command;

class SendBirthdayAnniversaryWishes extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'leads:send-wishes
                            {--dry-run : Execute simulation without actually dispatching WhatsApp messages}
                            {--force : Bypass already-wished checks and force re-send}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Daily automated cron to send celebratory Birthday and Anniversary WhatsApp greetings to leads with deduplication';

    /**
     * Execute the console command.
     */
    public function handle(WhatsAppService $whatsapp): int
    {
        $isDryRun = (bool) $this->option('dry-run');
        $isForce = (bool) $this->option('force');
        $nowIst = now('Asia/Kolkata');
        $todayMonthDay = $nowIst->format('m-d');
        $currentYear = (int) $nowIst->year;
        $wishSettings = WishSetting::currentSettings();
        $birthdayEnabled = (bool) ($wishSettings['birthday_enabled'] ?? true);
        $anniversaryEnabled = (bool) ($wishSettings['anniversary_enabled'] ?? true);

        $this->info("====================================================================");
        $this->info(" Running Daily WhatsApp Greetings Automation [Date: " . $nowIst->toFormattedDateString() . " IST] ");
        $this->info(" Time: " . $nowIst->format('h:i:s A T') . " | Timezone: Asia/Kolkata (IST)");
        $this->info(" Mode: " . ($isDryRun ? "DRY-RUN SIMULATION (No messages sent)" : "LIVE DISPATCH") . ($isForce ? " [FORCE OVERRIDE]" : ""));
        $this->info(" WhatsApp Status: " . ($whatsapp->isConfigured() ? "CONFIGURED & READY" : "NOT CONFIGURED (Missing WHATSAPP_API_KEY / WHATSAPP_PHONE_NUMBER_ID)"));
        $this->info(" Admin Toggles: Birthday=" . ($birthdayEnabled ? "ON" : "OFF") . " | Anniversary=" . ($anniversaryEnabled ? "ON" : "OFF"));
        $this->info("====================================================================\n");

        $stats = [
            'birthdays_found' => 0,
            'birthdays_whatsapp_sent' => 0,
            'birthdays_already_wished' => 0,
            'anniversaries_found' => 0,
            'anniversaries_whatsapp_sent' => 0,
            'anniversaries_already_wished' => 0,
            'skipped_duplicates' => 0,
            'errors' => 0,
        ];

        $this->processOccasionWishes(
            occasion: 'birthday',
            isEnabled: $birthdayEnabled,
            dateColumn: 'birth_date',
            wishedYearColumn: 'last_birthday_wished_year',
            emoji: '🎂',
            label: 'Birthday',
            whatsapp: $whatsapp,
            nowIst: $nowIst,
            todayMonthDay: $todayMonthDay,
            currentYear: $currentYear,
            isDryRun: $isDryRun,
            isForce: $isForce,
            stats: $stats
        );

        $this->processOccasionWishes(
            occasion: 'anniversary',
            isEnabled: $anniversaryEnabled,
            dateColumn: 'anniversary_date',
            wishedYearColumn: 'last_anniversary_wished_year',
            emoji: '💐',
            label: 'Anniversary',
            whatsapp: $whatsapp,
            nowIst: $nowIst,
            todayMonthDay: $todayMonthDay,
            currentYear: $currentYear,
            isDryRun: $isDryRun,
            isForce: $isForce,
            stats: $stats
        );

        $this->info("\n====================================================================");
        $this->info(" Summary -> Birthdays WhatsApp: {$stats['birthdays_whatsapp_sent']} | Anniversaries WhatsApp: {$stats['anniversaries_whatsapp_sent']} | Merged Leads: {$stats['skipped_duplicates']} | Errors: {$stats['errors']}");
        $this->info("====================================================================");

        return $stats['errors'] > 0 ? Command::FAILURE : Command::SUCCESS;
    }

    /**
     * Process WhatsApp wishes for a single occasion ('birthday' or 'anniversary').
     */
    private function processOccasionWishes(
        string $occasion,
        bool $isEnabled,
        string $dateColumn,
        string $wishedYearColumn,
        string $emoji,
        string $label,
        WhatsAppService $whatsapp,
        $nowIst,
        string $todayMonthDay,
        int $currentYear,
        bool $isDryRun,
        bool $isForce,
        array &$stats
    ): void {
        $statPrefix = $occasion === 'birthday' ? 'birthdays' : 'anniversaries';
        $this->info("\n--- Checking {$label}s matching [MM-DD: {$todayMonthDay}] ---");

        if (!$isEnabled) {
            $this->warn("  [PAUSED] {$label} WhatsApp auto-send is turned OFF by Admin. Skipping.");
            return;
        }

        if (!$isDryRun && !$whatsapp->isConfigured()) {
            $this->warn("  [SKIPPED] WhatsApp API is not configured. Skipping {$label} dispatch.");
            return;
        }

        $allMatching = Lead::whereNotNull($dateColumn)
            ->whereRaw("DATE_FORMAT({$dateColumn}, '%m-%d') = ?", [$todayMonthDay])
            ->where(function ($q) {
                $q->whereNull('record_status')->orWhere('record_status', '!=', 'deleted');
            })
            ->whereNotNull('phone')
            ->where('phone', '!=', '')
            ->get();

        $alreadyWished = $allMatching->filter(fn ($lead) => (int) ($lead->{$wishedYearColumn} ?? 0) === $currentYear);
        $stats["{$statPrefix}_already_wished"] = $alreadyWished->count();

        $eligibleLeads = $isForce
            ? $allMatching
            : $allMatching->filter(fn ($lead) => empty($lead->{$wishedYearColumn}) || (int) $lead->{$wishedYearColumn} < $currentYear);

        $stats["{$statPrefix}_found"] = $eligibleLeads->count();

        if ($stats["{$statPrefix}_already_wished"] > 0 && !$isForce) {
            $this->line("  {$stats["{$statPrefix}_already_wished"]} lead(s) with {$occasion} today were already sent wishes for {$currentYear} (use --force to override).");
        }

        $this->info("Found {$stats["{$statPrefix}_found"]} eligible {$occasion} lead record(s) to send.");

        if ($eligibleLeads->isEmpty()) {
            $this->line("No {$occasion} greetings scheduled for today.\n");
            return;
        }

        // Deduplicate per customer across multiple lead records using normalized phone
        $groups = $eligibleLeads->groupBy(function ($lead) use ($whatsapp) {
            $normPhone = $whatsapp->normalizePhone($lead->phone);
            return $normPhone ? ('phone:' . $normPhone) : ('lead:' . $lead->id);
        });

        $whatsAppSet = [];

        foreach ($groups as $groupKey => $leadsGroup) {
            $count = $leadsGroup->count();
            if ($count > 1) {
                $stats['skipped_duplicates'] += ($count - 1);
                $this->line("  [Deduplication] Multiple leads ({$count}) merged for key: {$groupKey}.");
            }

            $primaryLead = $leadsGroup->sortByDesc('id')->first();
            $normPhone = $whatsapp->normalizePhone($primaryLead->phone);

            if (!$normPhone) {
                continue;
            }

            if ($isDryRun) {
                if (!isset($whatsAppSet[$normPhone])) {
                    $tplName = config("services.whatsapp.templates.{$occasion}.name", $occasion === 'birthday' ? 'brithtemp' : 'annitem');
                    $tplId = config("services.whatsapp.templates.{$occasion}.id", '');
                    $this->info("  [DRY-RUN] WhatsApp Template '{$tplName}' (ID: {$tplId}) -> +{$normPhone} (Customer: {$primaryLead->name})");
                    $whatsAppSet[$normPhone] = true;
                    $stats["{$statPrefix}_whatsapp_sent"]++;
                }
                continue;
            }

            if (isset($whatsAppSet[$normPhone])) {
                continue;
            }

            $waResult = $occasion === 'birthday'
                ? $whatsapp->sendBirthdayWish($normPhone, (string) $primaryLead->name)
                : $whatsapp->sendAnniversaryWish($normPhone, (string) $primaryLead->name);

            if (!empty($waResult['success'])) {
                $whatsAppSet[$normPhone] = true;
                $stats["{$statPrefix}_whatsapp_sent"]++;
                $msgId = $waResult['message_id'] ?? 'sent';
                $this->info("  [WHATSAPP SENT] {$label} Wish -> +{$normPhone} ({$primaryLead->name})");

                Lead::whereIn('id', $leadsGroup->pluck('id'))->update([
                    $wishedYearColumn => $currentYear,
                ]);

                foreach ($leadsGroup as $lead) {
                    LeadFollowUp::create([
                        'lead_id' => $lead->id,
                        'user_id' => $lead->assigned_to ?? 1,
                        'follow_up_date' => $nowIst->toDateString(),
                        'follow_up_time' => $nowIst->format('h:i A'),
                        'type' => 'WhatsApp',
                        'notes' => "{$emoji} Happy {$label} greetings sent via WhatsApp (+{$normPhone}, id: {$msgId}) by CRM scheduler.",
                        'status' => 'Completed',
                    ]);
                }
            } elseif (empty($waResult['skipped'])) {
                $stats['errors']++;
                $this->error("  [WHATSAPP ERROR] +{$normPhone}: " . ($waResult['message'] ?? 'Unknown error'));
            }
        }
    }
}
