<?php

namespace App\Console\Commands;

use App\Actions\Auth\BootstrapAdministrator;
use App\Concerns\PasswordValidationRules;
use App\Exceptions\Auth\BootstrapNotAllowedException;
use App\Support\EmailNormalizer;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;

#[Signature('stockflow:bootstrap-admin')]
#[Description('Create the initial StockFlow administrator')]
class BootstrapAdministratorCommand extends Command
{
    use PasswordValidationRules;

    /**
     * Execute the console command.
     */
    public function handle(BootstrapAdministrator $action): int
    {
        $name = $this->ask('Administrator name:');
        $email = $this->ask('Administrator email:');
        $password = $this->secret('Password:', false);
        $passwordConfirmation = $this->secret('Confirm password:', false);
        if ($email !== null) {
            $email = EmailNormalizer::normalize($email);
        }
        $validator = Validator::make([
            'name' => $name,
            'email' => $email,
            'password' => $password,
            'password_confirmation' => $passwordConfirmation,
        ],
            [
                'name' => 'required|string|max:255',
                'email' => 'required|string|email|max:255',
                'password' => $this->passwordRules(),
                'password_confirmation' => 'required|string',
            ]);

        if ($validator->fails()) {
            $this->error('Administrator data is invalid.');
            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        $validated = $validator->validated();
        try {
            $action->handle($validated['name'], $validated['email'], $validated['password']);

            $this->info('Administrator created successfully.');

            return self::SUCCESS;
        } catch (BootstrapNotAllowedException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
    }
}
