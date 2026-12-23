<?php

declare(strict_types=1);

use App\Mail\Template\MailTemplate;
use App\Mail\Template\MailTemplateService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Saving only a subject used to store a copy of the default body with it. A stored body that is word for
 * word one a release shipped is taken as such a copy, and becomes NULL, which follows the default. A row
 * with no subject of its own either goes, as the edit screen keeps none for a mail left at its default.
 */
return new class extends Migration
{
    /** @var array<string, array<string, list<string>>> template key => locale => md5 of each default body released up to 4.0.0-alpha.4 */
    private const RELEASED_BODIES = [
        'diary-comment' => [
            'en' => ['e984fb600344adf5169737a4a11c2b62'],
            'ja' => ['e984fb600344adf5169737a4a11c2b62'],
        ],
        'diary-posted' => [
            'en' => ['6a286aecfb3c4330a1e876d7d86d5e9b'],
            'ja' => ['eb5e480eed9e35a94fc76e8fb61780fa', '1ebf4c62205e0936b5c2651e851be863'],
        ],
        'direct-message-received' => [
            'en' => ['3cdfbf13736afafe8b5d526ce02abca4'],
            'ja' => ['fde179f5710023ed6e7df1cf4bdf4426', 'f7217ec35477c61ba4ddf97395ba9b32'],
        ],
        'email-change-confirm' => [
            'en' => ['768ef664a6b6237432651c8cb508f1b5'],
            'ja' => ['da5f6c9ceda19f7c68304d36de6b0895'],
        ],
        'email-change-notice' => [
            'en' => ['4dd435c6b9b84c431911db559ffe302d'],
            'ja' => ['aa3f299505485e9d1cdcc100b85608ff', '765de7994ed5012fd5e8dd393616a2b3'],
        ],
        'friend-accepted' => [
            'en' => ['a05145c06c34888cf573695c73866e2c'],
            'ja' => ['c346956f6f3a1e4f59e3abe501b789b1', '556c57b6ea4664e8340e26cdd3026ffd'],
        ],
        'friend-requested' => [
            'en' => ['1137243ec796b2a9332ce2fcbf442c09'],
            'ja' => ['caa6768a2470f8a6f89843526e98e770', 'cc30a6701b46263feacb8c34cec3ef5d'],
        ],
        'group-join' => [
            'en' => ['fea6d934b8ab12068235cfed90100d19'],
            'ja' => ['b6bcd5cfec3f8ed06dd49fe591401817', '1ef3625ed0dd61e6b4610ad9c867dfe5'],
        ],
        'group-join-request' => [
            'en' => ['5f46b2fdc6e55d12c7fd3690da15883d'],
            'ja' => ['13b8c72f38913407f0ac9b3f0e59207b'],
        ],
        'group-posting' => [
            'en' => ['345abbc4cd91359bfd0001c5decc3bcc'],
            'ja' => ['345abbc4cd91359bfd0001c5decc3bcc'],
        ],
        'group-talk-mention' => [
            'en' => ['50f8d77423581bc0b41b0d1e0422919d'],
            'ja' => ['4680dfd464d5191db423ab8ddfc2a5c4', 'a299142954b623a8d89352039674d04b'],
        ],
        'group-talk-message' => [
            'en' => ['0307b43c9837d94ad5ec51fc53528589'],
            'ja' => ['0cada59883ff35aabc79cae2d16abe06', '295cd342d2ce7c6893af889a84a4e889'],
        ],
        'member-capacity-request' => [
            'en' => ['1fbedaedb970f624959ff0b29cb23ba3'],
            'ja' => ['28d3bc06d2faa7d3ea2315c808a4d287'],
        ],
        'mfa-codes-paused' => [
            'en' => ['d218e5f12461a6887086eb64c1899cfb', '84ead05daeaf03fd312ddab5cd8f66d5'],
            'ja' => ['76b42a713758d78eeca97f0998eab696', '00d22d09d0d532839372536c969cdedc', 'f02ea4ec2914139097f493cf69e3e533'],
        ],
        'mfa-disabled' => [
            'en' => ['6834babb354e77b5c416fd0a1e31a116', '50e123ec9c9b5b10a6786416503b636e'],
            'ja' => ['f0a0bcaf2a09d0a06e921391584d8693', 'd0bcd2427f8e05bde1bbcab7bfd960a6', '50e8b1e379c895db28d16c01fe906f07'],
        ],
        'mfa-enabled' => [
            'en' => ['5a7ca9e919a33efe445fd3fd88243943', 'a3b099a90bd9f143047ef5db3819a8ce'],
            'ja' => ['461ee053bb1df46afa40b47452ea24bb', '1cd364c032b3d9fc9f8b7ffafbbd827c', 'a31466cd60eb8758d2d9a517eb00b512'],
        ],
        'mfa-login-codes-paused' => [
            'en' => ['bd816d35014f9365ca84d18662e81b70'],
            'ja' => ['e2435a223294669961e959a98f5880b8'],
        ],
        'passkey-registered' => [
            'en' => ['6928ef86933acd825f37c9e08ccc6e60'],
            'ja' => ['128d2f26df47647811383638166e0fec', '6e003d60c5b1ca34dfad0b1045598fc8'],
        ],
        'passkey-removed' => [
            'en' => ['36cf0d44bb20022b5f55a6468580b520'],
            'ja' => ['55d8e5c43223e6091f19ce1ec3686e97', 'e1ac28a2bab6ac303c35e2121838cb6d'],
        ],
        'password-changed' => [
            'en' => ['ecbf3fe8fb287568da46ab74b1a2f5e1'],
            'ja' => ['bcff266aef9eb97059a8cf51339419cf', '8540e00cf10bac03eab97e1737b4cdba'],
        ],
        'password-reset' => [
            'en' => ['f538e15f5bbf15cd19a744e6d4b031c3'],
            'ja' => ['a7f191990988584aa4691103e85b23e0', '1c6cf94fff5cc7cd352c4714b844cecb'],
        ],
        'registration-complete' => [
            'en' => ['f54b46f371ff76448493a67fee6bd340'],
            'ja' => ['72660de40902c6ce9c4c70aa46201ace', '6e0841f79d93c7d63ec1fe172a22a167'],
        ],
        'registration-link' => [
            'en' => ['2f2cd4ad07675645a4bd352a3e668ec5'],
            'ja' => ['e807644e0713e7d86a32496e7bb825f7', '49add865e8128d22b84e5176ddfd7889'],
        ],
        'signature' => [
            'en' => ['742e1773b9faaccc10b9dd40861187cb'],
            'ja' => ['9aa29f03b776bfdc86fe5abe40f82e19'],
        ],
        'timeline-mention' => [
            'en' => ['3bb17d2632ce024d5354c9cc1c9a4ba4'],
            'ja' => ['383e07025b1a015f8771bf32dbd645a8', 'b2fbb33c09fb17a7b1614e7fb0b7e730'],
        ],
        'timeline-posting' => [
            'en' => ['35636cadb2e8f475b9c388e8d5eb6ae9'],
            'ja' => ['35636cadb2e8f475b9c388e8d5eb6ae9'],
        ],
        'withdrawal-admin-notice' => [
            'en' => ['afad133d0e00dd8b763c51e0c24d736a'],
            'ja' => ['9f305b51187866e3c4e4ab97a9d29a64', 'b2fa4654171f17ea4c6b86f27ba3af38'],
        ],
        'withdrawal-complete' => [
            'en' => ['ee49aa1669288a09051d9d1e2c5e5ed8'],
            'ja' => ['56a7b7e0c9b7d27d817e3b825f02a3a0', 'b14ac0720344bd68fc2b0d8b96e6806a'],
        ],
    ];

    public function up(): void
    {
        Schema::table('mail_template_translations', function (Blueprint $table) {
            $table->text('body')->nullable()->change();
        });

        foreach ($this->translations()->whereNotNull('t.body')->get() as $row) {
            // A body imported from OpenPNE 3 may hold the line endings a browser posts.
            $hash = md5(str_replace("\r\n", "\n", $row->body));
            if (! in_array($hash, self::RELEASED_BODIES[$row->key][$row->locale] ?? [], true)) {
                continue;
            }

            $stored = DB::table('mail_template_translations')->where('id', $row->id);
            (string) $row->subject === '' ? $stored->delete() : $stored->update(['body' => null]);
        }

        app(MailTemplateService::class)->clearCache();
    }

    public function down(): void
    {
        foreach ($this->translations()->whereNull('t.body')->get() as $row) {
            DB::table('mail_template_translations')->where('id', $row->id)
                ->update(['body' => MailTemplate::tryFrom($row->key)?->defaultBody($row->locale) ?? '']);
        }

        Schema::table('mail_template_translations', function (Blueprint $table) {
            $table->text('body')->nullable(false)->change();
        });
    }

    private function translations(): Builder
    {
        return DB::table('mail_template_translations as t')
            ->join('mail_templates as m', 'm.id', '=', 't.mail_template_id')
            ->select(['t.id', 'm.key', 't.locale', 't.subject', 't.body']);
    }
};
