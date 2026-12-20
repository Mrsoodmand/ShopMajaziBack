<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * Emoji in tickets. These columns were utf8 (3 bytes per character), which has no room for an emoji, so saving a
 * ticket, a reply or an admin's edit with one failed with "Incorrect string value". utf8mb4 holds everything utf8
 * does, so the text already stored keeps its value. histories.detail keeps the text of a ticket or message before an
 * edit (Admin\TicketApiController), so it has to hold emoji too.
 */
return new class extends Migration
{
    private const COLUMNS = [
        'tickets' => ['subject' => 'VARCHAR(255)'],
        'ticket_details' => ['detail' => 'TEXT'],
        'histories' => ['detail' => 'TEXT'],
    ];

    public function up(): void
    {
        foreach (self::COLUMNS as $Table => $Columns) {
            foreach ($Columns as $Column => $Type) {
                DB::statement("ALTER TABLE `$Table` MODIFY `$Column` $Type CHARACTER SET utf8mb4 COLLATE utf8mb4_persian_ci NULL DEFAULT NULL");
            }
        }
    }

    /** Nothing to undo: the old code reads utf8mb4 as well, and going back to utf8 would fail on, or lose, saved emoji. */
    public function down(): void
    {
    }
};
