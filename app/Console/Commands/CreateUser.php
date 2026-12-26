<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

class CreateUser extends Command
{
    protected $signature = 'app:user {email} {--name=}';

    protected $description = 'إضافة مستخدم للداشبورد أو تغيير كلمة سره (مفيش تسجيل عام)';

    public function handle(): int
    {
        $email = mb_strtolower($this->argument('email'));
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->error('إيميل غير صحيح.');

            return self::FAILURE;
        }
        $password = $this->secret('كلمة السر (10 حروف على الأقل)');
        if (mb_strlen((string) $password) < 10) {
            $this->error('كلمة السر قصيرة.');

            return self::FAILURE;
        }
        $user = User::firstOrNew(['email' => $email]);
        $user->name = $this->option('name') ?: ($user->name ?: strstr($email, '@', true));
        $user->password = $password;
        $user->save();
        $this->info("تم: $email");

        return self::SUCCESS;
    }
}
