<?php
namespace App\Application\Inventory;

use Illuminate\Support\Facades\DB;

final class PostStockCount
{
    public function __construct(private PostInventoryMovement $movements) {}

    public function execute(int $stockCountId,int $userId): void
    {
        DB::transaction(function () use ($stockCountId,$userId) {
            $count=DB::table('stock_counts')->lockForUpdate()->find($stockCountId);
            if (! $count || $count->status!=='draft') throw new \DomainException('Stock count is not open.');
            $company=(int)$count->company_id;
            // Required even when every difference is zero.
            InventoryTenantGuard::requireWriter($company,$userId);
            if (!DB::table('warehouses')->where('id',$count->warehouse_id)->where('company_id',$company)
                ->where('active',true)->exists()) throw new \DomainException('Invalid count warehouse.');
            $lines=DB::table('stock_count_lines')->where('stock_count_id',$stockCountId)
                ->orderBy('product_id')->orderBy('warehouse_location_id')->limit(1001)->lockForUpdate()->get();
            if ($lines->isEmpty() || $lines->count()>1000) throw new \DomainException('Invalid stock count size.');
            $seen=[];$prepared=[];
            foreach($lines as $line){
                $key=$line->product_id.':'.$line->warehouse_location_id;
                if (isset($seen[$key]) || $line->counted_quantity===null ||
                    !DB::table('products')->where('id',$line->product_id)->where('company_id',$company)->where('active',true)->exists() ||
                    !DB::table('warehouse_locations')->where('id',$line->warehouse_location_id)->where('warehouse_id',$count->warehouse_id)
                        ->where('active',true)->exists())
                    throw new \DomainException('Duplicate, foreign or incomplete stock count line.');
                $seen[$key]=true;
                $system=StockCountQuantity::units($line->system_quantity);
                $counted=StockCountQuantity::units($line->counted_quantity);
                $balance=DB::table('inventory_balances')->where('company_id',$company)->where('warehouse_id',$count->warehouse_id)
                    ->where('warehouse_location_id',$line->warehouse_location_id)->where('product_id',$line->product_id)
                    ->lockForUpdate()->first();
                $current=StockCountQuantity::units($balance->on_hand??0);
                $reserved=StockCountQuantity::units($balance->reserved??0);
                $available=StockCountQuantity::units($balance->available??0);
                if ($current!==$system || $current-$reserved!==$available || $counted<$reserved)
                    throw new \DomainException('Stale count or active reservations conflict.');
                $prepared[]=[$line,$counted-$system];
            }
            foreach($prepared as [$line,$difference]){
                DB::table('stock_count_lines')->where('id',$line->id)->update([
                    'difference'=>StockCountQuantity::decimal($difference),'updated_at'=>now()]);
                if ($difference!==0) {
                    $this->movements->execute($company,(int)$line->product_id,(int)$count->warehouse_id,(int)$line->warehouse_location_id,
                        'stock_count_adjustment',$difference/10000,'stock_count_line',(int)$line->id,$userId,null,$count->number);
                }
            }
            DB::table('stock_counts')->where('id',$stockCountId)->update([
                'status'=>'posted','posted_by'=>$userId,'posted_at'=>now(),'updated_at'=>now()
            ]);
            DB::table('audit_logs')->insert([
                'company_id'=>$company,'actor_user_id'=>$userId,'entity_type'=>'stock_count','entity_id'=>(string)$stockCountId,
                'event_type'=>'inventory.stock_count_posted','metadata'=>json_encode(['line_count'=>count($prepared)],JSON_THROW_ON_ERROR),'created_at'=>now()
            ]);
        });
    }
}
