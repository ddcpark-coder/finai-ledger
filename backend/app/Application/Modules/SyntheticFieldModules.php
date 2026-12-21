<?php

namespace App\Application\Modules;

use App\Application\Integrations\CompanyWorkflowAccess;
use Illuminate\Support\Facades\DB;

// Local pilot only. Licensed selection is deployment-owned. Company settings
// can only narrow it. These IDs do not change the legacy runtime module map.
final class SyntheticFieldModules
{
    private const REQUIRES = ['B04'=>[], 'B11'=>[], 'B05'=>['B04','B11'], 'D03'=>['B05']];
    private const EVENT = 'synthetic_modules.field_selection';

    private function validate(array $enabled): array
    {
        $licensed = config('finai.synthetic_field_licenses', []);
        abort_unless(array_is_list($enabled) && count(array_unique($enabled)) === count($enabled), 422);
        foreach ($enabled as $id) {
            abort_unless(is_string($id) && isset(self::REQUIRES[$id]) && in_array($id, $licensed, true), 403);
            abort_if(array_diff(self::REQUIRES[$id], $enabled), 409, 'Missing module dependency.');
        }
        sort($enabled, SORT_STRING);
        return $enabled;
    }

    private function current(int $company): array
    {
        abort_unless(app()->environment(['local','testing']) && config('finai.synthetic_field_licenses'), 404);
        $row = DB::table('audit_logs')->where('company_id', $company)->where('event_type', self::EVENT)
            ->where('entity_type', 'field_modules')->where('entity_id', (string)$company)->orderByDesc('id')->first();
        return $row ? json_decode($row->metadata, true, 8, JSON_THROW_ON_ERROR) : ['version'=>0,'enabled'=>[]];
    }

    public function requireDelivery(int $company): void
    {
        $state = $this->current($company);
        abort_unless(in_array('D03', $this->validate($state['enabled']), true), 403);
    }

    public function manage(int $company, int $actor, ?array $selection): array
    {
        return DB::transaction(function () use ($company, $actor, $selection) {
            abort_unless(DB::table('companies')->where('id',$company)->where('active',true)->lockForUpdate()->first(),403);
            try {
                CompanyWorkflowAccess::requirePermission($company,$actor,'settings.manage');
            } catch (\DomainException) { abort(403); }
            abort_unless(DB::table('users')->where('id',$actor)->whereNotNull('two_factor_confirmed_at')->exists(),403);
            $state = $this->current($company);
            if ($selection !== null) {
                abort_unless($selection['version'] === $state['version'],409);
                $enabled = $this->validate($selection['enabled']);
                if ($enabled !== $state['enabled']) {
                    $state = ['version'=>$state['version']+1,'enabled'=>$enabled];
                    DB::table('audit_logs')->insert(['company_id'=>$company, 'actor_user_id'=>$actor,
                        'event_type'=>self::EVENT,'entity_type'=>'field_modules','entity_id'=>(string)$company,
                        'metadata'=>json_encode($state,JSON_THROW_ON_ERROR),'created_at'=>now()]);
                }
            }
            return $state+['company_id'=>$company,'requires'=>self::REQUIRES,
                'licensed'=>array_values(array_intersect(array_keys(self::REQUIRES),config('finai.synthetic_field_licenses'))),
                'demo_only'=>true,'real_sync_enabled'=>false];
        });
    }
}
