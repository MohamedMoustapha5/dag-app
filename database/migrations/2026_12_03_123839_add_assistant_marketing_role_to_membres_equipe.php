<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('membres_equipe', function (Blueprint $table) {
            $table->enum('role', [
                'PROMOTRICE',
                'JURISTE',
                'COMMUNICATION_MARKETING',
                'ASSISTANT_MARKETING',
                'CONTROLE_GESTION',
                'CREATION_CONTENU',
                'DEVELOPPEUR',
                'CYBERSECURITE',
            ])->change();
        });
    }

    public function down(): void
    {
        if (DB::table('membres_equipe')->where('role', 'ASSISTANT_MARKETING')->exists()) {
            throw new RuntimeException('Des membres ont le rôle Assistant Marketing : changez-leur de rôle avant d\'annuler cette migration.');
        }

        DB::table('droits_roles')->where('role', 'ASSISTANT_MARKETING')->delete();

        Schema::table('membres_equipe', function (Blueprint $table) {
            $table->enum('role', [
                'PROMOTRICE',
                'JURISTE',
                'COMMUNICATION_MARKETING',
                'CONTROLE_GESTION',
                'CREATION_CONTENU',
                'DEVELOPPEUR',
                'CYBERSECURITE',
            ])->change();
        });
    }
};
