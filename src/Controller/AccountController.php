<?php
/*********************************************************************************
 * This file is part of Myddleware.
 * @package Myddleware
 * @copyright Copyright (C) 2013 - 2015  Stéphane Faure - CRMconsult EURL
 * @copyright Copyright (C) 2015 - 2016  Stéphane Faure - Myddleware ltd - contact@myddleware.com
 * @link http://www.myddleware.com
 *
 * This file is part of Myddleware.
 *
 * Myddleware is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * Myddleware is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with Myddleware.  If not, see <http://www.gnu.org/licenses/>.
 *********************************************************************************/

namespace App\Controller;

use Psr\Log\LoggerInterface;
use App\Manager\ToolsManager;
use App\Form\Type\ProfileFormType;
use App\Form\Type\UpdatePasswordType;
use App\Form\Type\TwoFactorAuthFormType;
use App\Service\AlertBootstrapInterface;
use App\Service\TwoFactorAuthService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use App\Entity\Config;
use App\Entity\User;


use App\Service\DebugLogger;
#[Route('/account')]
class AccountController extends AbstractController
{
    private DebugLogger $debugLogger;
    /**
     * @var ToolsManager
     */
    private $toolsManager;
    /**
     * @var LoggerInterface
     */
    private $logger;
    /**
     * @var ParameterBagInterface
     */
    private $params;
    /**
     * @var TranslatorInterface
     */
    private $translator;
    /**
     * @var KernelInterface
     */
    private $kernel;
    /**
     * @var EntityManagerInterface
     */
    private $entityManager;
    /**
     * @var string
     */
    private $env;

    /**
     * @var AlertBootstrapInterface
     */
    private $alert;

    /**
     * @var TwoFactorAuthService
     */
    private $twoFactorAuthService;

    /**
     * @var SerializerInterface
     */
    private $serializer;

    /**
     * @var ValidatorInterface
     */
    private $validator;

    public function __construct(
        KernelInterface $kernel,
        LoggerInterface $logger,
        EntityManagerInterface $entityManager,
        ParameterBagInterface $params,
        TranslatorInterface $translator,
        ToolsManager $toolsManager,
        AlertBootstrapInterface $alert,
        TwoFactorAuthService $twoFactorAuthService,
        DebugLogger $debugLogger,
        ?SerializerInterface $serializer = null,
        ?ValidatorInterface $validator = null
    ) {
        $this->debugLogger = $debugLogger;
        $this->kernel = $kernel;
        $this->env = $kernel->getEnvironment();
        $this->logger = $logger;
        $this->entityManager = $entityManager;
        $this->params = $params;
        $this->translator = $translator;
        $this->toolsManager = $toolsManager;
        $this->alert = $alert;
        $this->twoFactorAuthService = $twoFactorAuthService;
        $this->serializer = $serializer;
        $this->validator = $validator;
    }

    #[Route('/locale/{locale}', name: 'account_locale', options: ['expose' => true])]
    public function changeLocale(string $locale, Request $request): RedirectResponse
    {
        $this->debugLogger->logStart(__CLASS__, __FUNCTION__, ['locale' => $locale, 'request' => $request]);
        $__debugReturn = null;
        try {
        $request->getSession()->set('_locale', $locale);

        return $__debugReturn = $this->redirect($request->headers->get('referer'));
    } finally {
            $this->debugLogger->logEnd(__CLASS__, __FUNCTION__, $__debugReturn);
        }
    }

    #[Route('/old', name: 'my_account_old')]
    public function account(Request $request, UserPasswordHasherInterface $hasher, TranslatorInterface $translator)
    {
        $this->debugLogger->logStart(__CLASS__, __FUNCTION__, ['request' => $request, 'hasher' => $hasher, 'translator' => $translator]);
        $__debugReturn = null;
        try {
        $user = $this->getUser();
        $em = $this->entityManager;
        $form = $this->createForm(ProfileFormType::class, $user);
        $form->handleRequest($request);
        $timezone = $user->getTimezone();
        
        // Get or create the 2FA record for this user
        $twoFactorAuth = $this->twoFactorAuthService->getOrCreateTwoFactorAuth($user);
        $twoFactorAuthForm = $this->createForm(TwoFactorAuthFormType::class, $twoFactorAuth);
        $twoFactorAuthForm->handleRequest($request);
        
        // Check if SMTP is configured
        $smtpConfigured = false;
        if (file_exists(__DIR__ . '/../../.env.local')) {
            try {
                (new Dotenv())->load(__DIR__ . '/../../.env.local');
                
                // Check for MAILER_URL configuration
                $mailerUrl = $_ENV['MAILER_URL'] ?? null;
                if (isset($mailerUrl) && $mailerUrl !== '' && $mailerUrl !== 'null://localhost' && $mailerUrl !== false) {
                    $smtpConfigured = true;
                }
                
                // Check for Brevo API key
                $brevoApiKey = $_ENV['BREVO_APIKEY'] ?? null;
                if (!empty($brevoApiKey)) {
                    $smtpConfigured = true;
                }
            } catch (\Exception $e) {
                $this->logger->warning('Error loading environment variables: ' . $e->getMessage());
            }
        }
        
        if ($form->isSubmitted() && $form->isValid()) {
            $request->getSession()->set('_timezone', $timezone);
            $this->entityManager->flush();
            $this->addFlash('account.profile.success', $translator->trans('account.profile.updated_successfully'));
            return $__debugReturn = $this->redirectToRoute('my_account_old');
        }
        
        if ($twoFactorAuthForm->isSubmitted() && $twoFactorAuthForm->isValid()) {
            // If SMTP is not configured, disable 2FA
            if (!$smtpConfigured && $twoFactorAuth->isEnabled()) {
                $twoFactorAuth->setEnabled(false);
                $this->addFlash('account.twofa.danger', $translator->trans('account.twofa.smtp_required'));
            } else {
                $this->addFlash('account.twofa.success', $translator->trans('account.twofa.updated_successfully'));
            }
            
            $this->entityManager->flush();
            return $__debugReturn = $this->redirectToRoute('my_account_old');
        }

        return $__debugReturn = $this->render('Account/index.html.twig', [
            'locale' => $request->getLocale(),
            'form' => $form->createView(), // change profile form
            'twoFactorAuthForm' => $twoFactorAuthForm->createView(),
            'smtpConfigured' => $smtpConfigured,
        ]);
    } finally {
            $this->debugLogger->logEnd(__CLASS__, __FUNCTION__, $__debugReturn);
        }
    }

    #[Route('/reset-password', name: 'my_account_reset_password')]
    public function resetPasswordAction(Request $request, UserPasswordHasherInterface $hasher, TranslatorInterface $translator)
    {
        $this->debugLogger->logStart(__CLASS__, __FUNCTION__, ['request' => $request, 'hasher' => $hasher, 'translator' => $translator]);
        $__debugReturn = null;
        try {
        $em = $this->entityManager;
        $user = $this->getUser();

        if (!$user instanceof User) {
            throw $this->createAccessDeniedException('You must be logged in to reset your password.');
        }

        $form = $this->createForm(UpdatePasswordType::class, $user);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {

            // start by getting the request all
            $requestData = $request->request->all();

            // then get the old password from the request data
            $oldPassword = $requestData['update_password']['oldPassword'];

            // first we test whether the old password input is correct
            if ($hasher->isPasswordValid($user, $oldPassword)) {
                $newHashedPassword = $hasher->hashPassword($user, $user->getPlainPassword());
                $user->setPassword($newHashedPassword);
                $em->persist($user);
                $em->flush();
                $this->addFlash('account.password.success', $translator->trans('password_reset.success'));

                return $__debugReturn = $this->redirectToRoute('account_modern');
            } else {
                 $this->addFlash('account.password.danger', $translator->trans('password_reset.incorrect_password'));
            }
        }

        return $__debugReturn = $this->render('Account/resetPassword.html.twig', [
            'form' => $form->createView(),
        ]);
    } finally {
            $this->debugLogger->logEnd(__CLASS__, __FUNCTION__, $__debugReturn);
        }
    }

    #[Route('/download', name: 'download_log')]
    public function downloadFileAction()
    {
        $this->debugLogger->logStart(__CLASS__, __FUNCTION__, []);
        $__debugReturn = null;
        try {
        if ($this->env === "dev") {
            $logType = 'dev.log';
        } else {
            $logType = 'prod.log';
        }
        $cwd = getcwd();
        $cwdWithoutPublic = preg_replace('/\\\\public$/', '', $cwd);
        $varPath = "\\var\log\\".$logType;
        $file = $cwdWithoutPublic . $varPath;
        $absolutePathFile = realpath($file);

        // If realpath returns empty, try with Linux path
        if (!$absolutePathFile) {
            $cwdWithoutPublic = preg_replace('/\/public$/', '', $cwd);
            $varPath = "/var/log/" . $logType;
            $file = $cwdWithoutPublic . $varPath;
            $absolutePathFile = realpath($file);
        }
       

        $response = new BinaryFileResponse($absolutePathFile);
        $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, $logType);
        return $__debugReturn = $response;
    } finally {
            $this->debugLogger->logEnd(__CLASS__, __FUNCTION__, $__debugReturn);
        }
    }

    #[Route('/emptylog', name: 'empty_log')]
    public function emptyLogAction(Request $request): Response
    {
        $this->debugLogger->logStart(__CLASS__, __FUNCTION__, ['request' => $request]);
        $__debugReturn = null;
        try {
        if ($this->env === "dev") {
            $logType = 'dev.log';
        } else {
            $logType = 'prod.log';
        }
        $cwd = getcwd();
        $cwdWithoutPublic = preg_replace('/\\\\public$/', '', $cwd);
        $varPath = "\\var\log\\".$logType;
        $file = $cwdWithoutPublic . $varPath;
        $absolutePathFile = realpath($file);

        // If realpath returns empty, try with Linux path
        if (!$absolutePathFile) {
            $cwdWithoutPublic = preg_replace('/\/public$/', '', $cwd);
            $varPath = "/var/log/" . $logType;
            $file = $cwdWithoutPublic . $varPath;
            $absolutePathFile = realpath($file);
        }

        // Open the file in write mode
        $handle = fopen($absolutePathFile, 'w');

        // Check if the file was successfully opened
        if ($handle) {
            // Truncate the file by writing an empty string to it
            fwrite($handle, '');

            // Close the file
            fclose($handle);
        }

        return $__debugReturn = $this->redirect($request->headers->get('referer'));
    } finally {
            $this->debugLogger->logEnd(__CLASS__, __FUNCTION__, $__debugReturn);
        }
    }

    #[Route('/', name: 'account_modern')]
    public function accountModern(): Response
    {
        $this->debugLogger->logStart(__CLASS__, __FUNCTION__, []);
        $__debugReturn = null;
        try {
        return $__debugReturn = $this->render('Account/account-js.html.twig');
    } finally {
            $this->debugLogger->logEnd(__CLASS__, __FUNCTION__, $__debugReturn);
        }
    }

    #[Route('/api/account/info', name: 'api_account_info', methods: ['GET'])]
    public function getAccountInfo(Request $request): JsonResponse
    {
        $this->debugLogger->logStart(__CLASS__, __FUNCTION__, ['request' => $request]);
        $__debugReturn = null;
        try {
        $user = $this->getUser();
        
        if (!$user) {
            return $__debugReturn = new JsonResponse(['error' => 'User not authenticated'], 401);
        }
        
        // Get current locale
        $locale = $request->getLocale();
        
        // Get translations for the current locale
        $translations = [
            'account' => [
                'title' => $this->translator->trans('view_account.title'),
                'sections' => [
                    'personal_info' => $this->translator->trans('view_account.sections.personal_info'),
                    'logs' => $this->translator->trans('view_account.sections.logs'),
                    'password' => $this->translator->trans('view_account.sections.password'),
                    'twofa' => $this->translator->trans('view_account.sections.twofa')
                ],
                'fields' => [
                    'username' => $this->translator->trans('form.username'),
                    'email' => $this->translator->trans('form.email'),
                    'language' => $this->translator->trans('view_account.fields.language'),
                    'timezone' => $this->translator->trans('view_account.fields.timezone'),
                    'date_format' => $this->translator->trans('view_account.fields.date_format'),
                    'export_separator' => $this->translator->trans('view_account.fields.export_separator'),
                    'charset' => $this->translator->trans('view_account.fields.charset'),
                    'current_password' => $this->translator->trans('form.current_password'),
                    'new_password' => $this->translator->trans('form.new_password'),
                    'confirm_password' => $this->translator->trans('form.new_password_confirmation')
                ],
                'buttons' => [
                    'save' => $this->translator->trans('view_account.button.save'),
                    'download_logs' => $this->translator->trans('view_account.button.download_logs'),
                    'empty_logs' => $this->translator->trans('view_account.button.empty_logs'),
                    'update_password' => $this->translator->trans('view_account.button.update_password')
                ],
                'tabs' => [
                    'general' => $this->translator->trans('view_account.tabs.general'),
                    'security' => $this->translator->trans('view_account.tabs.security')
                ],
                'messages' => [
                    'twofa_description' => $this->translator->trans('view_account.info.twofa_description'),
                    'smtp_warning' => $this->translator->trans('Two-factor authentication requires email configuration. Please configure either SMTP settings or Brevo API key first.'),
                    'confirm_empty_logs' => $this->translator->trans('Are you sure you want to empty the logs? This action cannot be undone.')
                ]
            ]
        ];
        
        // Check if SMTP is configured
        $smtpConfigured = false;
        if (file_exists(__DIR__ . '/../../.env.local')) {
            try {
                (new Dotenv())->load(__DIR__ . '/../../.env.local');
                
                // Check for MAILER_URL configuration
                $mailerUrl = $_ENV['MAILER_URL'] ?? null;
                if (isset($mailerUrl) && $mailerUrl !== '' && $mailerUrl !== 'null://localhost' && $mailerUrl !== false) {
                    $smtpConfigured = true;
                }
                
                // Check for Brevo API key
                $brevoApiKey = $_ENV['BREVO_APIKEY'] ?? null;
                if (!empty($brevoApiKey)) {
                    $smtpConfigured = true;
                }
            } catch (\Exception $e) {
                $this->logger->warning('Error loading environment variables: ' . $e->getMessage());
            }
        }
        
        // Get two-factor auth status
        $twoFactorAuth = $this->twoFactorAuthService->getOrCreateTwoFactorAuth($user);
        
        // Get all available locales
        $locales = [];
        $defaultLocale = $request->getLocale();
        
        // Get list of available translations
        $translationDir = $this->params->get('kernel.project_dir') . '/translations';
        if (is_dir($translationDir)) {
            $translationFiles = scandir($translationDir);
            foreach ($translationFiles as $file) {
                if (preg_match('/^messages\.([a-z]{2})\.ya?ml$/', $file, $matches)) {
                    $locales[] = $matches[1];
                }
            }
        }
        
        // If no translations found, provide default ones
        if (empty($locales)) {
            $locales = ['en', 'fr'];
        }
        
        // Get user preferences from database or defaults
        $dateFormat = $user->getDateFormat() ?? 'Y-m-d';
        $exportSeparator = $user->getCsvSeparator() ?? ',';
        $encoding = $request->getSession()->get('_encoding', 'UTF-8');
        
        return $__debugReturn = new JsonResponse([
            'id' => $user->getId(),
            'username' => $user->getUsername(),
            'email' => $user->getEmail(),
            'roles' => $user->getRoles(),
            'timezone' => $user->getTimezone() ?? 'UTC',
            'currentLocale' => $defaultLocale,
            'availableLocales' => $locales,
            'twoFactorEnabled' => $twoFactorAuth->isEnabled(),
            'smtpConfigured' => $smtpConfigured,
            'dateFormat' => $dateFormat,
            'exportSeparator' => $exportSeparator,
            'encoding' => $encoding,
            'translations' => $translations
        ]);
    } finally {
            $this->debugLogger->logEnd(__CLASS__, __FUNCTION__, $__debugReturn);
        }
    }

    #[Route('/api/account/profile/update', name: 'api_account_profile_update', methods: ['POST'])]
    public function updateProfile(Request $request): JsonResponse
    {
        $this->debugLogger->logStart(__CLASS__, __FUNCTION__, ['request' => $request]);
        $__debugReturn = null;
        try {
        $user = $this->getUser();
        
        if (!$user) {
            return $__debugReturn = new JsonResponse(['error' => 'User not authenticated'], 401);
        }
        
        $data = json_decode($request->getContent(), true);
        
        if (!$data) {
            return $__debugReturn = new JsonResponse(['error' => 'Invalid JSON data'], 400);
        }
        
        // Basic validation
        $errors = [];
        
        if (isset($data['email']) && !filter_var($data['email'], FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'Invalid email format';
        }
        
        if (!empty($errors)) {
            return $__debugReturn = new JsonResponse(['errors' => $errors], 400);
        }
        
        // Update user data
        if (isset($data['username']) && !empty($data['username'])) {
            $user->setUsername($data['username']);
        }
        
        if (isset($data['email']) && !empty($data['email'])) {
            $user->setEmail($data['email']);
        }
        
        if (isset($data['timezone']) && !empty($data['timezone'])) {
            try {
                new \DateTimeZone($data['timezone']); // Validate timezone
                $user->setTimezone($data['timezone']);
                $request->getSession()->set('_timezone', $data['timezone']);
            } catch (\Exception $e) {
                return $__debugReturn = new JsonResponse(['errors' => ['Invalid timezone']], 400);
            }
        }
        
        // Store date format in database
        if (isset($data['dateFormat'])) {
            // Validate date format
            $validFormats = ['Y-m-d', 'd/m/Y', 'm/d/Y', 'd.m.Y'];
            if (in_array($data['dateFormat'], $validFormats)) {
                $user->setDateFormat($data['dateFormat']);
            }
        }
        
        if (isset($data['exportSeparator'])) {
            // Validate export separator
            $validSeparators = [',', ';', "\t", '|'];
            if (in_array($data['exportSeparator'], $validSeparators)) {
                $user->setCsvSeparator($data['exportSeparator']);
                $request->getSession()->set('_export_separator', $data['exportSeparator']);
            }
        }
        
        if (isset($data['encoding'])) {
            // Validate encoding
            $validEncodings = ['UTF-8', 'ISO-8859-1', 'Windows-1252'];
            if (in_array($data['encoding'], $validEncodings)) {
                $request->getSession()->set('_encoding', $data['encoding']);
            }
        }
        
        $this->entityManager->flush();
        
        return $__debugReturn = new JsonResponse(['success' => true, 'message' => 'Profile updated successfully']);
    } finally {
            $this->debugLogger->logEnd(__CLASS__, __FUNCTION__, $__debugReturn);
        }
    }

    #[Route('/api/account/password/update', name: 'api_account_password_update', methods: ['POST'])]
    public function updatePassword(Request $request, UserPasswordHasherInterface $hasher): JsonResponse
    {
        $this->debugLogger->logStart(__CLASS__, __FUNCTION__, ['request' => $request, 'hasher' => $hasher]);
        $__debugReturn = null;
        try {
        $user = $this->getUser();
        
        if (!$user instanceof User) {
        return $__debugReturn = new JsonResponse(['error' => 'User not authenticated or invalid user type'], 401);
        }
        
        $data = json_decode($request->getContent(), true);
        
        if (!$data) {
            return $__debugReturn = new JsonResponse(['error' => 'Invalid JSON data'], 400);
        }
        
        // Validate input
        if (!isset($data['oldPassword']) || empty($data['oldPassword'])) {
            return $__debugReturn = new JsonResponse(['error' => 'Current password is required'], 400);
        }
        
        if (!isset($data['plainPassword']) || empty($data['plainPassword'])) {
            return $__debugReturn = new JsonResponse(['error' => 'New password is required'], 400);
        }
        
        // Check if old password is valid
        if (!$hasher->isPasswordValid($user, $data['oldPassword'])) {
            return $__debugReturn = new JsonResponse(['error' => 'Current password is incorrect'], 400);
        }
        
        // Update password
        $newHashedPassword = $hasher->hashPassword($user, $data['plainPassword']);
        $user->setPassword($newHashedPassword);
        
        $this->entityManager->flush();
        
        return $__debugReturn = new JsonResponse(['success' => true, 'message' => 'Password updated successfully']);
    } finally {
            $this->debugLogger->logEnd(__CLASS__, __FUNCTION__, $__debugReturn);
        }
    }

    // get config from the table config

    #[Route('/api/account/config', name: 'api_account_config', methods: ['GET'])]
    public function getConfig(Request $request): JsonResponse
    {
        $this->debugLogger->logStart(__CLASS__, __FUNCTION__, ['request' => $request]);
        $__debugReturn = null;
        try {
        // get the pager from the config repository
        $config = [];
        $config['pager'] = $this->entityManager->getRepository(Config::class)->findPager()['value'] ?? '20';
        // get the search limit from the config repository
        $config['search_limit'] = $this->entityManager->getRepository(Config::class)->getSearchLimit()['value'] ?? '1000';
        // get the maximum search time (in seconds) from the config repository
        $config['search_timeout'] = $this->entityManager->getRepository(Config::class)->getSearchTimeout();

        return $__debugReturn = new JsonResponse(['success' => true, 'config' => $config]);
    } finally {
            $this->debugLogger->logEnd(__CLASS__, __FUNCTION__, $__debugReturn);
        }
    }

    #[Route('/api/account/twofactor/update', name: 'api_account_twofactor_update', methods: ['POST'])]
    public function updateTwoFactor(Request $request): JsonResponse
    {
        $this->debugLogger->logStart(__CLASS__, __FUNCTION__, ['request' => $request]);
        $__debugReturn = null;
        try {
        $user = $this->getUser();
        
        if (!$user) {
            return $__debugReturn = new JsonResponse(['error' => 'User not authenticated'], 401);
        }
        
        $data = json_decode($request->getContent(), true);
        
        if (!$data) {
            return $__debugReturn = new JsonResponse(['error' => 'Invalid JSON data'], 400);
        }
        
        // Check if SMTP is configured
        $smtpConfigured = false;
        if (file_exists(__DIR__ . '/../../.env.local')) {
            try {
                (new Dotenv())->load(__DIR__ . '/../../.env.local');
                
                // Check for MAILER_URL configuration
                $mailerUrl = $_ENV['MAILER_URL'] ?? null;
                if (isset($mailerUrl) && $mailerUrl !== '' && $mailerUrl !== 'null://localhost' && $mailerUrl !== false) {
                    $smtpConfigured = true;
                }
                
                // Check for Brevo API key
                $brevoApiKey = $_ENV['BREVO_APIKEY'] ?? null;
                if (!empty($brevoApiKey)) {
                    $smtpConfigured = true;
                }
            } catch (\Exception $e) {
                $this->logger->warning('Error loading environment variables: ' . $e->getMessage());
            }
        }
        
        // Get two-factor auth record
        $twoFactorAuth = $this->twoFactorAuthService->getOrCreateTwoFactorAuth($user);
        
        // If SMTP is not configured, disable 2FA
        if (!$smtpConfigured && isset($data['enabled']) && $data['enabled']) {
            return $__debugReturn = new JsonResponse([
                'error' => 'Two-factor authentication requires email configuration. Please configure either SMTP settings or Brevo API key first.'
            ], 400);
        }
        
        // Update 2FA settings
        if (isset($data['enabled'])) {
            $twoFactorAuth->setEnabled($data['enabled']);
        }
        
        $this->entityManager->flush();
        
        return $__debugReturn = new JsonResponse(['success' => true, 'message' => 'Two-factor authentication settings updated successfully']);
    } finally {
            $this->debugLogger->logEnd(__CLASS__, __FUNCTION__, $__debugReturn);
        }
    }

    #[Route('/api/account/locale', name: 'api_account_locale', methods: ['POST'])]
    public function apiChangeLocale(Request $request): JsonResponse
    {
        $this->debugLogger->logStart(__CLASS__, __FUNCTION__, ['request' => $request]);
        $__debugReturn = null;
        try {
        $data = json_decode($request->getContent(), true);
        
        if (!$data || !isset($data['locale'])) {
            return $__debugReturn = new JsonResponse(['error' => 'Locale is required'], 400);
        }
        
        $locale = $data['locale'];
        
        // Get list of available translations
        $translationDir = $this->params->get('kernel.project_dir') . '/translations';
        $validLocales = ['en', 'fr']; // Default locales
        
        if (is_dir($translationDir)) {
            $translationFiles = scandir($translationDir);
            foreach ($translationFiles as $file) {
                if (preg_match('/^messages\.([a-z]{2})\.ya?ml$/', $file, $matches)) {
                    $validLocales[] = $matches[1];
                }
            }
            // Remove duplicates
            $validLocales = array_unique($validLocales);
        }
        
        if (!in_array($locale, $validLocales)) {
            return $__debugReturn = new JsonResponse([
                'error' => sprintf('Invalid locale. Valid locales are: %s', implode(', ', $validLocales))
            ], 400);
        }
        
        try {
            // Set the locale in session
            $request->getSession()->set('_locale', $locale);
            
            return $__debugReturn = new JsonResponse([
                'success' => true,
                'message' => sprintf('Locale changed to %s', $locale)
            ]);
            
        } catch (\Exception $e) {
            return $__debugReturn = new JsonResponse([
                'error' => 'Failed to change locale: ' . $e->getMessage()
            ], 500);
        }
    } finally {
            $this->debugLogger->logEnd(__CLASS__, __FUNCTION__, $__debugReturn);
        }
    }

    #[Route('/api/account/logs/download', name: 'api_account_logs_download', methods: ['GET'])]
    public function apiDownloadLog(): Response
    {
        $this->debugLogger->logStart(__CLASS__, __FUNCTION__, []);
        $__debugReturn = null;
        try {
        if ($this->env === "dev") {
            $logType = 'dev.log';
        } else {
            $logType = 'prod.log';
        }
        
        $cwd = getcwd();
        $cwdWithoutPublic = preg_replace('/\\\\public$/', '', $cwd);
        $varPath = "\\var\log\\".$logType;
        $file = $cwdWithoutPublic . $varPath;
        $absolutePathFile = realpath($file);

        // If realpath returns empty, try with Linux path
        if (!$absolutePathFile) {
            $cwdWithoutPublic = preg_replace('/\/public$/', '', $cwd);
            $varPath = "/var/log/" . $logType;
            $file = $cwdWithoutPublic . $varPath;
            $absolutePathFile = realpath($file);
        }
        if (!$absolutePathFile || !file_exists($absolutePathFile)) {
            return new Response('Log file not found', 404);
        }
        $content = file_get_contents($absolutePathFile);
        $lines = explode("\n", $content);
        $filtered = array_filter($lines, function ($line) {
            return stripos($line, 'Deprecated') === false
                && stripos($line, 'TwoFactorAuthListener') === false
                && stripos($line, 'Stored the security token') === false
                && stripos($line, 'Matched route') === false
                && stripos($line, 'User authenticated') === false
                && stripos($line, 'User was reloaded') === false
                && stripos($line, 'Authenticator') === false;
        });
        $maxLineLength = 1000;
        $wrapped = [];
        foreach ($filtered as $line) {
            if (strlen($line) > $maxLineLength) {
                $wrapped = array_merge($wrapped, str_split($line, $maxLineLength));
            } else {
                $wrapped[] = $line;
            }
        }
        $filteredContent = implode("\n", $wrapped);

        $response = new Response($filteredContent);
        $response->headers->set('Content-Type', 'text/plain');
        $response->headers->set('Content-Disposition', $response->headers->makeDisposition(
            ResponseHeaderBag::DISPOSITION_ATTACHMENT,
            $logType
        ));
        return $__debugReturn = $response;
    } finally {
            $this->debugLogger->logEnd(__CLASS__, __FUNCTION__, $__debugReturn);
        }
    }

    #[Route('/api/account/logs/empty', name: 'api_account_logs_empty', methods: ['POST'])]
    public function apiEmptyLog(): JsonResponse
    {
        $this->debugLogger->logStart(__CLASS__, __FUNCTION__, []);
        $__debugReturn = null;
        try {
        // Check user permissions
        if (!$this->isGranted('ROLE_SUPER_ADMIN')) {
            return $__debugReturn = new JsonResponse(['error' => 'Permission denied'], 403);
        }

        if ($this->env === "dev") {
            $logType = 'dev.log';
        } else {
            $logType = 'prod.log';
        }

        $cwd = getcwd();
        $cwdWithoutPublic = preg_replace('/\\\\public$/', '', $cwd);
        $varPath = "\\var\log\\".$logType;
        $file = $cwdWithoutPublic . $varPath;
        $absolutePathFile = realpath($file);

        // If realpath returns empty, try with Linux path
        if (!$absolutePathFile) {
            $cwdWithoutPublic = preg_replace('/\/public$/', '', $cwd);
            $varPath = "/var/log/" . $logType;
            $file = $cwdWithoutPublic . $varPath;
            $absolutePathFile = realpath($file);
        }

        // Open the file in write mode
        $handle = fopen($absolutePathFile, 'w');

        // Check if the file was successfully opened
        if ($handle) {
            // Truncate the file by writing an empty string to it
            fwrite($handle, '');

            // Close the file
            fclose($handle);

            return $__debugReturn = new JsonResponse(['success' => true, 'message' => 'Log file emptied successfully']);
        }

        return $__debugReturn = new JsonResponse(['error' => 'Failed to empty log file'], 500);
    } finally {
            $this->debugLogger->logEnd(__CLASS__, __FUNCTION__, $__debugReturn);
        }
    }

    #[Route('/api/account/config/update', name: 'api_account_config_update', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function updateConfig(Request $request): JsonResponse
    {
        $this->debugLogger->logStart(__CLASS__, __FUNCTION__, ['request' => $request]);
        $__debugReturn = null;
        try {
        $user = $this->getUser();

        if (!$user) {
            return $__debugReturn = new JsonResponse(['error' => 'User not authenticated'], 401);
        }

        $data = json_decode($request->getContent(), true);

        if (!$data) {
            return $__debugReturn = new JsonResponse(['error' => 'Invalid JSON data'], 400);
        }

        $configRepository = $this->entityManager->getRepository(Config::class);

        // Update pager (rows per page)
        if (isset($data['rowsPerPage'])) {
            $rowsPerPage = intval($data['rowsPerPage']);
            if ($rowsPerPage < 1) {
                return $__debugReturn = new JsonResponse(['error' => 'Rows per page must be at least 1'], 400);
            }
            $configRepository->setPager($rowsPerPage);
        }

        // Update search limit (maximum results)
        if (isset($data['maximumResults'])) {
            $maximumResults = intval($data['maximumResults']);
            if ($maximumResults < 1) {
                return $__debugReturn = new JsonResponse(['error' => 'Maximum results must be at least 1'], 400);
            }
            $configRepository->setSearchLimit($maximumResults);
        }

        // Update the maximum search time (in seconds, 0 = no limit)
        if (isset($data['searchTimeout'])) {
            $searchTimeout = filter_var($data['searchTimeout'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 3600]]);
            if (false === $searchTimeout) {
                return $__debugReturn = new JsonResponse(['error' => 'Maximum search time must be between 0 and 3600 seconds'], 400);
            }
            $configRepository->setSearchTimeout($searchTimeout);
        }

        return $__debugReturn = new JsonResponse(['success' => true, 'message' => 'Configuration updated successfully']);
    } finally {
            $this->debugLogger->logEnd(__CLASS__, __FUNCTION__, $__debugReturn);
        }
    }
}
