<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up()
    {
        Schema::table("materials", function (Blueprint $table) {
            if (!Schema::hasColumn("materials", "auto_consume_from_orders")) {
                $table->boolean("auto_consume_from_orders")->default(true)->after("cost_price")->comment("Tu dong tru tieu thu");
            }
        });

        Schema::create("material_consumption_cycles", function (Blueprint $table) {
            $table->id();
            $table->timestamp("start_date");
            $table->string("created_by_name")->nullable();
            $table->timestamps();
        });

        DB::table("material_consumption_cycles")->insert([
            "start_date" => "2000-01-01 00:00:00",
            "created_by_name" => "System",
            "created_at" => now(),
            "updated_at" => now(),
        ]);
    }

    public function down()
    {
        Schema::table("materials", function (Blueprint $table) {
            $table->dropColumn("auto_consume_from_orders");
        });
        Schema::dropIfExists("material_consumption_cycles");
    }
};
