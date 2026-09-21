<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Lets an agent dismiss a handled conversation from the inbox without
     * touching the Lead. A conversation the customer writes into again
     * reopens itself (see WhatsAppConversationRepository::recordMessage) —
     * this only hides it, it never stops messages from being recorded.
     */
    public function up()
    {
        Schema::table('whatsapp_conversations', function (Blueprint $table) {
            $table->timestamp('closed_at')->nullable()->after('agent_last_read_at');
        });
    }

    public function down()
    {
        Schema::table('whatsapp_conversations', function (Blueprint $table) {
            $table->dropColumn('closed_at');
        });
    }
};
