<?php
require_once '../config.php';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admission Portal - <?php echo SITE_NAME; ?></title>
    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }
        
        /* body {
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            min-height: 100vh;
        } */
        
        body {
            /* FIXED: Ensure URL is quoted and using a robust path */
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            background: url('../images/Tower.jpg') no-repeat center center fixed;
            background-size: cover; /* Added for better responsiveness */
            min-height: 100vh;
        }
        
        /* NEW: Black Opacity Overlay */
        body::before {
            content: '';
            position: fixed;
            top: 0;
            left: 0;
            width: 100%;
            height: 100%;
            background-color: rgba(0, 0, 0, 0.6); /* Black color with 40% opacity */
            z-index: -1; /* Place it behind the login container */
        }
        .navbar {
            background: rgba(255, 255, 255, 0.1);
            backdrop-filter: blur(10px);
            padding: 20px 40px;
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        
        .navbar h1 {
            color: white;
            font-size: 24px;
        }
        
        .nav-links {
            display: flex;
            gap: 20px;
        }
        
        .nav-links a {
            color: white;
            text-decoration: none;
            font-weight: 600;
            padding: 8px 16px;
            border-radius: 5px;
            transition: all 0.3s;
        }
        
        .nav-links a:hover {
            background: rgba(255, 255, 255, 0.2);
        }
        
        .hero {
            text-align: center;
            padding: 80px 20px;
            color: white;
        }
        
        .hero h1 {
            font-size: 48px;
            margin-bottom: 20px;
        }
        
        .hero p {
            font-size: 20px;
            opacity: 0.9;
            margin-bottom: 40px;
        }
        
        .cta-buttons {
            display: flex;
            gap: 20px;
            justify-content: center;
            flex-wrap: wrap;
        }
        
        .btn {
            padding: 15px 40px;
            border-radius: 10px;
            font-size: 18px;
            font-weight: 600;
            text-decoration: none;
            transition: all 0.3s;
            display: inline-block;
        }
        
        .btn-primary {
            background: white;
            color: #667eea;
        }
        
        .btn-primary:hover {
            transform: translateY(-5px);
            box-shadow: 0 10px 30px rgba(255, 255, 255, 0.3);
        }
        
        .btn-secondary {
            background: rgba(255, 255, 255, 0.2);
            color: white;
            border: 2px solid white;
        }
        
        .btn-secondary:hover {
            background: rgba(255, 255, 255, 0.3);
        }
        
        .features {
            max-width: 1200px;
            margin: 0 auto;
            padding: 60px 20px;
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(300px, 1fr));
            gap: 30px;
        }
        
        .feature-card {
            background: white;
            padding: 30px;
            border-radius: 15px;
            box-shadow: 0 10px 30px rgba(0, 0, 0, 0.2);
            transition: all 0.3s;
        }
        
        .feature-card:hover {
            transform: translateY(-10px);
            box-shadow: 0 15px 40px rgba(0, 0, 0, 0.3);
        }
        
        .feature-icon {
            font-size: 50px;
            margin-bottom: 20px;
        }
        
        .feature-title {
            font-size: 22px;
            color: #333;
            margin-bottom: 15px;
        }
        
        .feature-desc {
            color: #666;
            line-height: 1.6;
        }
        
        .info-section {
            background: rgba(0, 0, 0, 0.2);
            backdrop-filter: blur(10px);
            padding: 60px 20px;
            margin-top: 40px;
        }
        
        .info-container {
            max-width: 1000px;
            margin: 0 auto;
            color: white;
        }
        
        .info-container h2 {
            font-size: 36px;
            margin-bottom: 30px;
            text-align: center;
        }
        
        .info-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(250px, 1fr));
            gap: 30px;
            margin-top: 40px;
        }
        
        .info-box {
            background: rgba(255, 255, 255, 0.1);
            padding: 25px;
            border-radius: 10px;
            border: 2px solid rgba(255, 255, 255, 0.2);
        }
        
        .info-box h3 {
            font-size: 20px;
            margin-bottom: 15px;
        }
        
        .info-box ul {
            list-style: none;
        }
        
        .info-box li {
            padding: 8px 0;
            padding-left: 25px;
            position: relative;
        }
        
        .info-box li::before {
            content: '✓';
            position: absolute;
            left: 0;
            color: #27ae60;
            font-weight: bold;
        }
        
        .footer {
            background: rgba(0, 0, 0);
            color: white;
            text-align: center;
            padding: 30px 20px;
        }
    </style>
</head>
<body>
    <nav class="navbar">
        <h1>🎓 <?php echo SITE_NAME; ?></h1>
        <div class="nav-links">
            <a href="../index.php">Student Login</a>
            <a href="track.php">Track Application</a>
        </div>
    </nav>
    
    <section class="hero">
        <h1>Welcome to Admission Portal</h1>
        <p>Start your journey with us today. Apply online and track your application status.</p>
        
        <div class="cta-buttons">
            <a href="apply.php" class="btn btn-primary">📝 Apply Now</a>
            <a href="track.php" class="btn btn-secondary">🔍 Track Application</a>
        </div>
    </section>
    
    <section class="features">
        <div class="feature-card">
            <div class="feature-icon">📋</div>
            <h3 class="feature-title">Easy Online Application</h3>
            <p class="feature-desc">
                Fill out your application form online in just a few minutes. 
                Save your progress and complete it at your convenience.
            </p>
        </div>
        
        <div class="feature-card">
            <div class="feature-icon">🔍</div>
            <h3 class="feature-title">Real-Time Tracking</h3>
            <p class="feature-desc">
                Track your application status anytime, anywhere. 
                Get instant updates on your admission progress.
            </p>
        </div>
        
        <div class="feature-card">
            <div class="feature-icon">📧</div>
            <h3 class="feature-title">Email Notifications</h3>
            <p class="feature-desc">
                Receive email notifications at every stage of your application. 
                Stay informed without checking manually.
            </p>
        </div>
    </section>
    
    <section class="info-section">
        <div class="info-container">
            <h2>Admission Requirements</h2>
            
            <div class="info-grid">
                <div class="info-box">
                    <h3>📄 Documents Needed</h3>
                    <ul>
                        <li>Birth Certificate (PSA)</li>
                        <li>Form 137 / Report Card</li>
                        <li>Grade 10 Report Card</li>
                        <li>Grade 11 Report Card</li>
                        <li>Grade 12 Report Card</li>
                        <li>Certificate of Good Moral</li>
                        <li>2x2 ID Picture</li>
                    </ul>
                </div>
                
                <div class="info-box">
                    <h3>✅ Eligibility</h3>
                    <ul>
                        <li>High School Graduate (K-12)</li>
                        <li>General Average: 75% or higher</li>
                        <li>Good Moral Character</li>
                        <li>Passed Entrance Exam (if required)</li>
                        <li>Completed Application Form</li>
                    </ul>
                </div>
                
                <div class="info-box">
                    <h3>📅 Important Dates</h3>
                    <ul>
                        <li>Application Period: Year Round</li>
                        <li>Review Time: 5-7 Business Days</li>
                        <li>Enrollment: Upon Approval</li>
                        <li>Classes Start: Check Schedule</li>
                    </ul>
                </div>
                
                <div class="info-box">
                    <h3>💡 Application Tips</h3>
                    <ul>
                        <li>Fill out all required fields</li>
                        <li>Double-check your information</li>
                        <li>Use valid email and phone</li>
                        <li>Save your application number</li>
                        <li>Check status regularly</li>
                    </ul>
                </div>
            </div>
            
            <div style="text-align: center; margin-top: 60px;">
                <h2 style="margin-bottom: 20px;">Ready to Get Started?</h2>
                <a href="apply.php" class="btn btn-primary" style="font-size: 20px; padding: 20px 50px;">
                    Apply for Admission Now →
                </a>
            </div>
        </div>
    </section>
    
    <footer class="footer">
        <p>&copy; <?php echo date('Y'); ?> <?php echo SITE_NAME; ?>. All rights reserved.</p>
        <p style="margin-top: 10px;">Need help? Contact: admission@school.edu | (02) 1234-5678</p>
    </footer>
</body>
</html>