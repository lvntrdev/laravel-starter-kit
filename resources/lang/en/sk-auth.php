<?php

return [

    'inactive' => 'Your account is inactive. Please contact an administrator.',
    'password_expired' => 'Your password has expired. Please set a new password to continue.',
    'turnstile' => [
        'required' => 'Please complete the security verification.',
        'failed' => 'Security verification failed. Please try again.',
        'load_failed' => 'Security verification could not be loaded. Please disable ad blockers or try again later.',
    ],

    'login' => [
        'title' => 'Sign In',
        'heading' => 'Welcome Back',
        'subtitle' => 'Please enter your credentials to continue',
        'email_label' => 'Email Address',
        'email_placeholder' => 'admin@company.com',
        'password_label' => 'Password',
        'forgot_password_link' => 'Forgot password?',
        'remember' => 'Remember me for 30 days',
        'submit' => 'Sign In',
        'no_account' => "Don't have an account?",
        'create_account' => 'Create an account',
        'passkey' => [
            'submit' => 'Sign in with a passkey',
            'failed' => 'Passkey sign-in failed. Try again or use your password.',
            'throttled' => 'Too many attempts. Wait a minute and try again.',
            'expired' => 'Your session has expired. Reload the page and try again.',
        ],
    ],

    'register' => [
        'title' => 'Register',
        'heading' => 'Register',
        'subtitle' => 'Create a new account',
        'first_name_label' => 'First Name',
        'first_name_placeholder' => 'First Name',
        'last_name_label' => 'Last Name',
        'last_name_placeholder' => 'Last Name',
        'email_label' => 'Email',
        'email_placeholder' => 'example@email.com',
        'password_label' => 'Password',
        'password_confirmation_label' => 'Confirm Password',
        'submit' => 'Register',
        'has_account' => 'Already have an account?',
        'sign_in' => 'Sign in',
    ],

    'social_login' => [
        'divider' => 'or',
        'continue_with' => 'Continue with :provider',
        'pending' => 'You are registering with your :provider account. It will be linked to your new account.',
        'pending_email' => 'You are registering with your :provider account (:email). It will be linked to your new account.',
        'pending_existing' => 'Already have an account here? Sign in with your password and link :provider from your profile.',
        'pending_cancel' => 'Register without linking',
        'cancelled' => 'Signing in with :provider was cancelled.',
        'failed' => 'Could not connect to :provider. Please try again.',
        'unknown' => 'This :provider account is not linked to an account here. Sign in with your password, then link it from your profile.',
        'link_expired' => 'The request to link :provider is no longer valid. Start again from your profile.',
        'taken' => 'This :provider account is already linked to another account.',
        'already_linked' => 'Your account already has a different :provider account linked. Remove it first.',
        'linked' => 'Your :provider account is linked. You can now sign in with it.',
    ],

    'forgot_password' => [
        'title' => 'Forgot Password',
        'heading' => 'Forgot Password',
        'subtitle' => 'Enter your email address and we will send you a password reset link.',
        'email_label' => 'Email',
        'email_placeholder' => 'example@email.com',
        'submit' => 'Send Password Reset Link',
        'back_to_login' => 'Back to sign in',
    ],

    'reset_password' => [
        'title' => 'Reset Password',
        'heading' => 'Reset Password',
        'subtitle' => 'Choose a new password for your account.',
        'email_label' => 'Email',
        'password_label' => 'New Password',
        'password_confirmation_label' => 'Confirm New Password',
        'submit' => 'Reset Password',
    ],

    'confirm_password' => [
        'title' => 'Confirm Password',
        'heading' => 'Confirm Password',
        'subtitle' => 'This is a secure area. Please confirm your password before continuing.',
        'password_label' => 'Password',
        'submit' => 'Confirm',
    ],

    'verify_email' => [
        'title' => 'Email Verification',
        'heading' => 'Email Verification',
        'subtitle' => 'Please verify your email address by clicking the link we sent to you.',
        'link_sent' => 'A new verification link has been sent to your email address.',
        'submit' => 'Resend Verification Email',
        'logout' => 'Log Out',
    ],

    'two_factor' => [
        'title' => 'Two-Factor Authentication',
        'heading' => 'Two-Factor Authentication',
        'subtitle' => 'Please enter the authentication code from your authenticator app.',
        'recovery_subtitle' => 'Please enter one of your emergency recovery codes.',
        'recovery_code_label' => 'Recovery Code',
        'submit' => 'Verify',
        'use_code' => 'Use authentication code',
        'use_recovery_code' => 'Use a recovery code',
    ],

    'password_expired_page' => [
        'title' => 'Password Expired',
        'heading' => 'Password Expired',
        'subtitle' => 'Your password has expired. Set a new password to continue.',
        'current_password_label' => 'Current Password',
        'password_label' => 'New Password',
        'password_confirmation_label' => 'Confirm New Password',
        'submit' => 'Update Password',
        'logout' => 'Sign out instead',
    ],

];
