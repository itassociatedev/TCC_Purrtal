<?php
namespace Database\Seeders;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use App\Models\TicketFaq;
class TicketFaqSeeder extends Seeder {
 public function run(): void {
  $content = json_decode(file_get_contents(database_path('seeders/data/ticket-faqs.json')), true, 512, JSON_THROW_ON_ERROR);
  DB::transaction(function () use ($content) {
   // Retire only unchanged generated starters; retain supervisor edits and historical links.
   foreach ($content['superseded_starters'] as $old) TicketFaq::where($old)->update(['published'=>false]);
   foreach ($content['faqs'] as $row) {
    unset($row['source_cell']);
    $key = ['category'=>$row['category'],'question'=>$row['question']];
    // Repeat installs never overwrite supervisor-authored answers or publication choices.
    // A deleted seeded answer must not reappear on a later installation/seed run.
    TicketFaq::withTrashed()->firstOrCreate($key, $row);
   }
  });
 }
}
