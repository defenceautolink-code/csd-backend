<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Password Reset OTP</title>
</head>
<body style="font-family: Arial, Helvetica, sans-serif; color: #1e293b; font-size: 14px; line-height: 1.6; margin: 0; padding: 20px;">
    <p>Hello {{ $user->name }},</p>

    <p>Your password reset OTP for Defence Autolink CRM is:</p>

    <p style="font-size: 24px; font-weight: bold; letter-spacing: 6px; margin: 16px 0;">{{ $otp }}</p>

    <p>This OTP is valid for {{ $validityMinutes }} minutes. Please do not share it with anyone.</p>


    <p>Regards,<br>Team Defence Autolink</p>
</body>
</html>
