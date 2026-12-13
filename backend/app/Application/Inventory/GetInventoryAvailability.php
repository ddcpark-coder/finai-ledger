<?php
namespace App\Application\Inventory;

use Illuminate\Support\Facades\DB;

final class GetInventoryAvailability
{
    public function execute(int $companyId,int $productId): array
    {
        if (!DB::table('products')->where('id',$productId)->where('company_id',$companyId)->where('active',true)->exists()) {
            throw new \DomainException('Product is foreign or inactive.');
        }
        // Never leak warehouse metadata across tenants, and never present
        // a truncated set of locations as a complete company total.
        $rows=DB::table('inventory_balances as b')
            ->join('warehouses as w',function($join) {
                $join->on('w.id','=','b.warehouse_id')->on('w.company_id','=','b.company_id');
            })
            ->join('warehouse_locations as l',function($join) {
                $join->on('l.id','=','b.warehouse_location_id')->on('l.warehouse_id','=','b.warehouse_id');
            })
            ->where('b.company_id',$companyId)->where('b.product_id',$productId)
            ->where('w.active',true)->where('l.active',true)
            ->orderByDesc('b.available')->orderBy('b.id')
            ->limit(1001)
            ->get([
                'b.warehouse_id','w.code as warehouse_code','w.name as warehouse_name',
                'b.warehouse_location_id','l.code as location_code',
                'b.on_hand','b.reserved','b.available','b.incoming'
            ]);
        if ($rows->count()>1000) throw new \DomainException('Availability exceeds complete location review limit.');
        $totals=['on_hand'=>0,'reserved'=>0,'available'=>0,'incoming'=>0];
        foreach ($rows as $row) {
            $units=[];
            foreach ($totals as $key=>$unused) {
                $units[$key]=StockCountQuantity::units($row->$key);
                $totals[$key]+=$units[$key];
            }
            if ($units['on_hand']-$units['reserved']!==$units['available'])
                throw new \DomainException('Inconsistent inventory availability.');
        }
        return [
            'total_on_hand'=>StockCountQuantity::decimal($totals['on_hand']),
            'total_reserved'=>StockCountQuantity::decimal($totals['reserved']),
            'total_available'=>StockCountQuantity::decimal($totals['available']),
            'total_incoming'=>StockCountQuantity::decimal($totals['incoming']),
            'locations'=>$rows->map(fn($x)=>(array)$x)->all(),
        ];
    }
}
