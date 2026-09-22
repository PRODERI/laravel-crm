<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * @return void
     */
    public function up()
    {
        Schema::table('whatsapp_conversations', function (Blueprint $table) {
            /**
             * WhatsApp's `pushName` for the contact: the name they set on
             * their own profile. Meta now addresses most contacts by LID, so
             * `phone_number` is frequently an opaque id and this is the only
             * readable label a conversation has. Self-declared and free to
             * change, which is why it is kept beside the Person's name rather
             * than replacing it.
             */
            $table->string('contact_name')->nullable()->after('phone_number');
        });
    }

    /**
     * Reverse the migrations.
     *
     * @return void
     */
    public function down()
    {
        Schema::table('whatsapp_conversations', function (Blueprint $table) {
            $table->dropColumn('contact_name');
        });
    }
};
