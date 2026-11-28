<?php
/*********************************************************************************
 * This file is part of Myddleware.

 * @package Myddleware
 * @copyright Copyright (C) 2013 - 2015  Stéphane Faure - CRMconsult EURL
 * @copyright Copyright (C) 2015 - 2016  Stéphane Faure - Myddleware ltd - contact@myddleware.com
 * @link http://www.myddleware.com

 This file is part of Myddleware.

 Myddleware is free software: you can redistribute it and/or modify
 it under the terms of the GNU General Public License as published by
 the Free Software Foundation, either version 3 of the License, or
 (at your option) any later version.

 Myddleware is distributed in the hope that it will be useful,
 but WITHOUT ANY WARRANTY; without even the implied warranty of
 MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 GNU General Public License for more details.

 You should have received a copy of the GNU General Public License
 along with Myddleware.  If not, see <http://www.gnu.org/licenses/>.
*********************************************************************************/

namespace App\Controller;

use App\Entity\Config;
use App\Entity\Connector;
use App\Entity\Rule;
use App\Entity\Solution;
use App\Form\ConnectorType;
use App\Manager\permission;
use App\Manager\SolutionManager;
use App\Manager\ToolsManager;
use App\Repository\RuleRepository;
use App\Service\ConnectorService;
use App\Service\SessionService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\NonUniqueResultException;
use Exception;
use Pagerfanta\Adapter\ArrayAdapter;
use Pagerfanta\Doctrine\ORM\QueryAdapter;
use Pagerfanta\Exception\NotValidCurrentPageException;
use Pagerfanta\Pagerfanta;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Annotation\Route;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\Component\Yaml\Yaml;
use Sensio\Bundle\FrameworkExtraBundle\Configuration\IsGranted;
use Illuminate\Encryption\Encrypter;

use App\Service\DebugLogger;
#[Route('/rule')]
class ConnectorController extends AbstractController
{
    private DebugLogger $debugLogger;
    protected $params;
    private SessionService $sessionService;
    private TranslatorInterface $translator;
    private EntityManagerInterface $entityManager;
    private SolutionManager $solutionManager;
    private LoggerInterface $logger;

    public function __construct(
        SolutionManager $solutionManager,
        SessionService $sessionService,
        TranslatorInterface $translator,
        EntityManagerInterface $entityManager,
        LoggerInterface $logger,
        DebugLogger $debugLogger
    ) {
        $this->debugLogger = $debugLogger;
        $this->solutionManager = $solutionManager;
        $this->sessionService = $sessionService;
        $this->translator = $translator;
        $this->entityManager = $entityManager;
        $this->logger = $logger;
        // Init parameters
        $configRepository = $this->entityManager->getRepository(Config::class);
        $configs = $configRepository->findAll();
        if (!empty($configs)) {
            foreach ($configs as $config) {
                $this->params[$config->getName()] = $config->getvalue();
            }
        }
    }

    /**
     * CALLBACK POUR LES APIS.
     */
    #[Route('/connector/callback/', name: 'connector_callback', options: ['expose' => true])]
    public function callBack()
    {
        $this->debugLogger->logStart(__CLASS__, __FUNCTION__, []);
        $__debugReturn = null;
        try {
        try {
            // Nom de la solution
            if (!$this->sessionService->isSolutionNameExist()) {
                return $__debugReturn = new Response('');
            }

            $solution_name = $this->sessionService->getSolutionName();
            $solution = $this->solutionManager->get($solution_name);

            // ETAPE 2 : Récupération du retour de la Popup en GET et génération du token final
            if (isset($_GET[$solution->nameFieldGet])) {
                $connectorSource = $this->sessionService->getParamConnectorSource();

                $solution->init($connectorSource); // Affecte les variables

                $solution->setAuthenticate($_GET[$solution->nameFieldGet]);

                if ($solution->refresh_token) { // Si RefreshToken
                    $this->sessionService->setParamConnectorSourceRefreshToken($solution->getRefreshToken());
                }

                $solution->login($connectorSource);

                // Sauvegarde des 2 jetons en session afin de les enregistrer dans les paramètres du connecteur
                $this->sessionService->setParamConnectorSourceToken($solution->getAccessToken());

                if ($solution->refresh_token) { // Si RefreshToken
                    $this->sessionService->setParamConnectorSourceRefreshToken($solution->getRefreshToken());
                }

                return $__debugReturn = $this->redirect($this->generateUrl('connector_callback'));
            }

            // SOLUTION AVEC POPUP ---------------------------------------------------------------------
            // ATAPE 1 si la solution utilise un callback et le js
            if ($solution->callback && $solution->js) {
                if (!$this->sessionService->isParamConnectorSourceExist()) {
                    $params_connexion_solution = $this->sessionService->getParamConnectorSource();
                }
                if (!$this->sessionService->isParamConnectorSourceTokenExist()) {
                    $params_connexion_solution['token'] = $this->sessionService->getParamConnectorSourceToken();
                }
                if (!$this->sessionService->isParamConnectorSourceRefreshTokenExist()) {
                    $params_connexion_solution['refreshToken'] = $this->sessionService->getParamConnectorSourceRefreshToken();
                }

                $solution->init($params_connexion_solution); // Affecte les variables

                $error = $solution->login($params_connexion_solution);

                // Gestion des erreurs retour méthode login
                if (!empty($error)) {
                    return $__debugReturn = new Response('');
                }

                // Autorisation de l'application
                if (!empty($_POST['solutionjs'])) {
                    // Déclenche la pop up
                    if (!empty($_POST['detectjs'])) {
                        $callbackUrl = $solution->getCreateAuthUrl((isset($_SERVER['HTTPS']) ? 'https://' : 'http://').$_SERVER['HTTP_HOST'].$this->generateUrl('connector_callback'));
                        if (!$this->sessionService->isParamConnectorSourceTokenExist()) {
                            $solution->setAccessToken($this->sessionService->getParamConnectorSourceToken());
                        }
                        // Redirection vers une autorisation manuel
                        else {
                            return $__debugReturn = new Response($solution->js.';'.urldecode($callbackUrl)); // Url de l'authentification prêt à être ouvert en popup
                        }

                        // 1er test de validité du Token
                        $testToken = $solution->testToken();

                        if (!empty($testToken['error']['code'])) {
                            if (401 == $testToken['error']['code'] || 404 == $testToken['error']['code']) {
                                $this->sessionService->setParamConnectorSourceToken(null);
                                $url = $solution->getCreateAuthUrl($callbackUrl);

                                return $__debugReturn = new Response($solution->js.';'.urldecode($url)); // Url de l'authentification prêt à être ouvert en popup
                            }
                        }

                        return $__debugReturn = new Response($solution->js.';'.$callbackUrl);	// tentative de connexion
                    } // detect js

                    if ($this->sessionService->isParamConnectorSourceTokenExist()) {
                        $solution->setAccessToken($this->sessionService->getParamConnectorSourceToken());
                    }
                    // 2nd Test la validité du token
                    $testToken = $solution->testToken();

                    // Erreur sans ouvrir la popup
                    if (404 == $testToken['error']['code'] || 0 === $testToken['error']['code']) {
                        return $__debugReturn = new Response('2;'.$testToken['error']['message']); // Error Not Found
                    }

                    if (isset($testToken['error']['code']) && !empty($testToken['error']['code']) && !empty($testToken['error']['message'])) {
                        return $__debugReturn = new Response($testToken['error']['code'].';'.$testToken['error']['message']);
                    }

                    if ($this->sessionService->isParamConnectorSourceTokenExist()) {
                        if (isset($testToken['error']['message']) && !empty($testToken['error']['message'])) {
                            return $__debugReturn = new Response($testToken['error']['message'].';'); // Erreur de connexion
                        }

                        $solution->connexion_valide = true;

                        return $__debugReturn = new Response(1); // Connexion réussi
                    }
                }

                return $__debugReturn = new Response('<script type="text/javascript" language="javascript">window.close();</script>'); // Ferme la popup automatiquement
            } // fin
            // SOLUTION AVEC POPUP ---------------------------------------------------------------------

                throw new Exception('Failed load class');
        } catch (Exception $e) {
            return $__debugReturn = new Response($e->getMessage());
        }

        return $__debugReturn = new Response('');
    } finally {
            $this->debugLogger->logEnd(__CLASS__, __FUNCTION__, $__debugReturn);
        }
    }

    /**
     * Contrôle si le fichier upload est valide puis le déplace.
     */
    #[Route('/connector/upload/{solution}', name: 'upload', options: ['expose' => true])]
    public function upload($solution): Response
    {
        $this->debugLogger->logStart(__CLASS__, __FUNCTION__, ['solution' => $solution]);
        $__debugReturn = null;
        try {
        if (isset($solution)) {
            $output_dir = __DIR__.'/../Custom/Solutions/'.trim($solution).'/file/';
            // Get canonicalized absolute pathname
            $path = realpath($output_dir);
            // If it exist, check if it's a directory
            if (false === $path || !is_dir($path)) {
                try {
                    if (!mkdir($output_dir, 755, true)) {
                        echo '0;'.'Directory '.$output_dir.' doesn\'t exist. Failed to create this directory. Please check directory Custom is readable by webuser. You can create manually the directory for the Sage wsdl too. ';
                        exit;
                    }
                } catch (Exception $e) {
                    echo '0;'.$e->getMessage().'. Please check you have the web user has the permission to write in the directory '.__DIR__.'/../Custom . ';
                    exit;
                }
            }
        }

        //Make sure the input is treated only as a filename (removes ../ and /)
        $safe_filename = basename($_GET['file']);

        // Remove the spaces
        $name_without_space = str_replace(' ', '_', $safe_filename);

        // Make the absolute path
        $path_delete_old = $output_dir . $name_without_space;

        // Make sure the path is actually inside the directory
        $real_output_dir = realpath($output_dir);
        $real_target_path = realpath(dirname($path_delete_old));

        if ($real_target_path === $real_output_dir && file_exists($path_delete_old)) {
            unlink($path_delete_old);
            echo '<br/><br/><p><span class="label label-warning">'.$this->translator->trans('create_connector.upload_delete').' : '.htmlentities($name_without_space).'</span></p>';
        }

        if ('all' == $solution) {
            if ($this->sessionService->isUploadNameExist()) {
                echo '1;'.$this->sessionService->getUploadName();
                $this->sessionService->removeUpload();
                exit;
            }

            if ($this->sessionService->isUploadErrorExist()) {
                echo '0;'.$this->sessionService->getUploadError();
                $this->sessionService->removeUpload();
                exit;
            }
        }

        if (isset($_FILES['myfile']) && isset($output_dir) && is_dir($output_dir)) {
            if ($_FILES['myfile']['error'] > 0) {
                $error = $_FILES['file']['error'];
                echo '0;'.$error;
                $this->sessionService->setUploadError($error);
            } else {
                // A list of permitted file extensions
                $configRepository = $this->entityManager->getRepository(Config::class);
                $extensionAllowed = $configRepository->findOneBy(['name' => 'extension_allowed']);
                if (!empty($extensionAllowed)) {
                    $allowedJson = $extensionAllowed->getValue();
                    if (!empty($allowedJson)) {
                        $allowed = json_decode($allowedJson);
                    }
                }
                $extension = pathinfo($_FILES['myfile']['name'], PATHINFO_EXTENSION);

                if (!in_array(strtolower($extension), $allowed)) {
                    echo '0;'.$this->translator->trans('create_connector.upload_error_ext');
                    exit;
                }

                $name_without_space = str_replace(' ', '_', $_FILES['myfile']['name']);
                $new_name = time().'_'.$name_without_space;

                if (move_uploaded_file($_FILES['myfile']['tmp_name'], $output_dir.$new_name)) {
                    echo '1;'.$this->translator->trans('create_connector.upload_success').' : '.$new_name;
                    $this->sessionService->setUploadName($new_name);
                    exit;
                }

                echo '0;'.$this->translator->trans('create_connector.upload_error');
                exit;

                exit;
            }
        } else {
            return $__debugReturn = $this->render('Connector/upload.html.twig', ['solution' => $solution]
            );
        }
    } finally {
            $this->debugLogger->logEnd(__CLASS__, __FUNCTION__, $__debugReturn);
        }
    }

    /**
     * CREATION D UN CONNECTEUR LISTE.
     */
    #[Route('/connector/create', name: 'regle_connector_create')]
    public function create(): Response
    {
        $this->debugLogger->logStart(__CLASS__, __FUNCTION__, []);
        $__debugReturn = null;
        try {
        $solutions = $this->entityManager->getRepository(Solution::class)->solutionActive();
        $lstArray = [];
        if (!empty($solutions)) {
            foreach ($solutions as $s) {
                $name = (string) $s->getName();
                if ($name !== '') {
                    $lstArray[$name] = ucfirst($name);
                }
            }
        }

        $lst_solution = ToolsManager::composeListHtml($lstArray, $this->translator->trans('create_rule.step1.list_empty'));
        $this->sessionService->setConnectorAnimation(false);
        $this->sessionService->setConnectorAddMessage('list');

        // use yaml file which is assets/controller-config.yaml
        $nonRequiredFields = $this->getNonRequiredFields();

        return $__debugReturn = $this->render('Connector/index.html.twig', [
            'solutions'         => $lst_solution,
            'nonRequiredFields' => $nonRequiredFields,
        ]);
    } finally {
            $this->debugLogger->logEnd(__CLASS__, __FUNCTION__, $__debugReturn);
        }
    }

    private function getNonRequiredFields()
    {
        $this->debugLogger->logStart(__CLASS__, __FUNCTION__, []);
        $__debugReturn = null;
        try {
        $yamlFile = __DIR__ . '/../../assets/connector-non-required-fields.yaml';
        $yaml = Yaml::parseFile($yamlFile);
        return $__debugReturn = $yaml['non-required-fields'];
    } finally {
            $this->debugLogger->logEnd(__CLASS__, __FUNCTION__, $__debugReturn);
        }
    }

    /**
     * CREATION D'UN CONNECTEUR.
     *
     * @return RedirectResponse|Response
     * @throws Exception
     */
    #[Route('/connector/insert', name: 'regle_connector_insert')]
    public function connectorInsert(Request $request)
    {
        $this->debugLogger->logStart(__CLASS__, __FUNCTION__, ['request' => $request]);
        try {
        $type = '';

        $solution = $this->entityManager
                            ->getRepository(Solution::class)
                            ->findOneBy(['name' => $this->sessionService->getParamConnectorSourceSolution()]);

        $connector = new Connector();
        $connector->setSolution($solution);

        if (null != $connector->getSolution()) {
            $fieldsLogin = $this->solutionManager->get($connector->getSolution()->getName())->getFieldsLogin();
        } else {
            $fieldsLogin = [];
        }

        $form = $this->createForm(ConnectorType::class, $connector, [
            'method' => 'PUT',
            'attr' => ['fieldsLogin' => $fieldsLogin, 'secret' => $this->getParameter('secret')],
        ]);

        if ('POST' == $request->getMethod() && $this->sessionService->isParamConnectorExist()) {
            try {
                $form->handleRequest($request);

                // start by getting all the data from the request
                $data = $request->request->all();

                $formName = $form->getName();

                $form->submit($data[$formName]);
                if ($form->isValid()) {
                    $solution = $connector->getSolution();
                    $multi = $solution->getSource() + $solution->getTarget();
                    if ($this->sessionService->getConnectorAnimation()) {
                        // animation add connector
                        $type = $this->sessionService->getParamConnectorAddType();
                        // si la solution ajouté n'existe pas dans la page en cours on va la rajouter manuellement
                        $solution = $this->sessionService->getParamConnectorSourceSolution();
                        if (!in_array($solution, json_decode($this->sessionService->getSolutionType($type)))) {
                            $this->sessionService->setParamConnectorValues($type.';'.$solution.';'.$multi.';'.$solution->getId());
                        }
                    }

                    $name = trim((string) $connector->getName());
                    if ($this->entityManager->getRepository(Connector::class)->existsActiveName($name)) {
                        $this->addFlash('connector.create.danger', $this->translator->trans('create_connector.duplicate_name'));
                        return $this->redirect($this->generateUrl('regle_connector_list'));
                    }

                    $connectorParams = $connector->getConnectorParams();
                    $connector->setConnectorParams(null);
                    $connector->setNameSlug($connector->getName());
                    $connector->setDateCreated(new \DateTime());
                    $connector->setDateModified(new \DateTime());
                    $connector->setCreatedBy($this->getUser()->getId());
                    $connector->setModifiedBy($this->getUser()->getId());
                    $connector->setDeleted(0);

                    $this->entityManager->persist($connector);
                    $this->entityManager->flush();

                    foreach ($connectorParams as $key => $cp) {
                        $cp->setConnector($connector);
                        $this->entityManager->persist($cp);
                        $this->entityManager->flush();
                    }

                    $this->sessionService->removeConnector();
                    if (
                            !empty($this->sessionService->getConnectorAddMessage())
                        && 'list' == $this->sessionService->getConnectorAddMessage()
                    ) {
                        $this->sessionService->removeConnectorAdd();

                        return $this->redirect($this->generateUrl('regle_connector_list'));
                    }
                    // animation
                    $message = '';
                    if (!empty($this->sessionService->getConnectorAddMessage())) {
                        $message = $this->sessionService->getConnectorAddMessage();
                    }
                    $this->sessionService->removeConnectorAdd();

                    return $this->render('Connector/createout_valid.html.twig', [
                        'message' => $message,
                        'type' => $type,
                    ]
                        );
                }
                dump($form);
                exit();

                return $this->redirect($this->generateUrl('regle_connector_list'));
                //-----------
            } catch (Exception $e) {
                $this->logger->error('Error : '.$e->getMessage().' File :  '.$e->getFile().' Line : '.$e->getLine());
                throw $this->createNotFoundException('Error : '.$e->getMessage().' File :  '.$e->getFile().' Line : '.$e->getLine());
            }
        }
    } finally {
            $this->debugLogger->logEnd(__CLASS__, __FUNCTION__);
        }
    }

    /**
     * LISTE DES CONNECTEURS.
     */
    #[Route('/connector/list', name: 'regle_connector_list', defaults: ['page' => 1])]
    #[Route('/connector/list/page-{page}', name: 'regle_connector_page', requirements: ['page' => '\d+'])]
    public function connectorList($page = 1): Response
    {
        $this->debugLogger->logStart(__CLASS__, __FUNCTION__, ['page' => $page]);
        $__debugReturn = null;
        try {
        try {
            // ---------------
            $compact['nb'] = 0;

            $compact = $this->nav_pagination([
                'adapter_em_repository' => $this->entityManager->getRepository(Connector::class)
                                            ->findListConnectorByUser($this->getUser()->isAdmin(), $this->getUser()->getId()),
                'maxPerPage' => $this->params['pager'] ?? 20,
                'page' => $page,
            ]);

            // Si tout se passe bien dans la pagination
            if ($compact) {
                // Si aucun connecteur
                if ($compact['nb'] < 1 && !intval($compact['nb'])) {
                    $compact['entities'] = '';
                    $compact['pager'] = '';
                }

                return $__debugReturn = $this->render('Connector/list.html.twig', [
                    'nb' => $compact['nb'],
                    'entities' => $compact['entities'],
                    'pager' => $compact['pager'],
                ]
                );
            }

            throw $this->createNotFoundException('Error');
            // ---------------
        } catch (Exception $e) {
            throw $this->createNotFoundException('Error : '.$e);
        }
    } finally {
            $this->debugLogger->logEnd(__CLASS__, __FUNCTION__, $__debugReturn);
        }
    }

    /**
     * SUPPRESSION DU CONNECTEUR.
     */
    #[Route('/connector/delete/{id}', name: 'connector_delete', methods: ['DELETE', 'POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function connectorDelete(Request $request, $id): RedirectResponse
    {
        $this->debugLogger->logStart(__CLASS__, __FUNCTION__, ['request' => $request, 'id' => $id]);
        $__debugReturn = null;
        try {
        $session = $request->getSession();
        if (isset($id)) {
            // Check permission
            if ($this->getUser()->isAdmin()) {
                $list_fields_sql = ['id' => $id];
            } else {
                $list_fields_sql =
                    ['id' => $id,
                        'createdBy' => $this->getUser()->getId(),
                    ];
            }

            // Get the connector using its id
            $connector = $this->entityManager
                        ->getRepository(Connector::class)
                        ->findOneBy($list_fields_sql);

            if (null === $connector) {
                return $__debugReturn = $this->redirect($this->generateUrl('regle_connector_list'));
            }
            try {
                /** @var RuleRepository $ruleRepository */
                $ruleRepository = $this->entityManager->getRepository(Rule::class);
                // Check if a rule uses this connector (source and target)
                $rule = $ruleRepository->findOneBy([
                    'connectorTarget' => $connector,
                    'deleted' => 0,
                ]);
                if (empty($rule)) {
                    $rule = $ruleRepository->findOneBy([
                        'connectorSource' => $connector,
                        'deleted' => 0,
                    ]);
                }
                // Error message in case a rule using this connector exists
                if (!empty($rule)) {
                    $session->set('error', [$this->translator->trans('error.connector.remove_with_rule').' '.$rule->getName()]);
                } else {
                    // Flag the connector as deleted
                    $connector->setDeleted(1);
                    $this->entityManager->persist($connector);
                    $this->entityManager->flush();

                    $this->addFlash('connector.delete.success', $this->translator->trans('delete_connector.success'));

                }
            } catch (\Doctrine\DBAL\DBALException $e) {
                $session->set('error', [$e->getPrevious()->getMessage()]);
            }

            return $__debugReturn = $this->redirect($this->generateUrl('regle_connector_list'));
        }
    } finally {
            $this->debugLogger->logEnd(__CLASS__, __FUNCTION__, $__debugReturn);
        }
    }

    /**
     * FICHE D'UN CONNECTEUR.
     * @throws Exception
     * @throws NonUniqueResultException
     * @throws NonUniqueResultException
     */
    #[Route('/connector/view/{id}', name: 'connector_open')]
    public function connectorOpen(Request $request, $id, ConnectorService $connectorService)
    {
        $this->debugLogger->logStart(__CLASS__, __FUNCTION__, ['request' => $request, 'id' => $id]);
        $__debugReturn = null;
        try {
        // Load connector with proper permissions check
        $qb = $this->entityManager->getRepository(Connector::class)->createQueryBuilder('c');
        $qb->select('c', 'cp')->leftjoin('c.connectorParams', 'cp');

        if ($this->getUser()->isAdmin()) {
            $qb->where('c.id = :id AND c.deleted = 0')->setParameter('id', $id);
        } else {
            $qb->where('c.id = :id and c.createdBy = :createdBy AND c.deleted = 0')
               ->setParameter('id', $id)
               ->setParameter('createdBy', $this->getUser()->getId());
        }

        $connector = $qb->getQuery()->getOneOrNullResult();

        if (!$connector) {
            throw $this->createNotFoundException("This connector doesn't exist");
        }

        // Create connector form
        // $form = $this->createForm(new ConnectorType($this->container), $connector, ['action' => $this->generateUrl('connector_open', ['id' => $id])]);

        if (null != $connector->getSolution()) {
            $fieldsLogin = $this->solutionManager->get($connector->getSolution()->getName())->getFieldsLogin();
        } else {
            $fieldsLogin = [];
        }

        // Warn the user when some params were encrypted with another secret (APP_SECRET changed):
        // they are displayed empty and must be re-entered.
        // Must be checked before createForm(): the form transformer replaces the encrypted values with the decrypted ones
        if ('GET' == $request->getMethod()) {
            $undecryptable = $connectorService->getUndecryptableParams($connector, $this->getParameter('secret'));
            if (!empty($undecryptable)) {
                $this->addFlash('connector.edit.warning', $this->translator->trans('edit_connector.decrypt_error', [
                    '%params%' => htmlspecialchars(implode(', ', $undecryptable)),
                ]));
            }
        }

        $form = $this->createForm(ConnectorType::class, $connector, [
            'action' => $this->generateUrl('connector_open', ['id' => $id]),
            'method' => 'POST',
            'attr' => ['fieldsLogin' => $fieldsLogin, 'secret' => $this->getParameter('secret')],
        ]);

        // If the connector has been changed
        if ('POST' == $request->getMethod()) {
            try {
                $form->handleRequest($request);
                if ($form->isSubmitted() && $form->isValid()) {
                    if (empty($connector->getName())) {
                        $request->getSession()->getFlashBag()->add('error', 'Connector name cannot be empty');
                        return $__debugReturn = $this->render('Connector/edit/fiche.html.twig', [
                            'connector' => $connector,
                            'form' => $form->createView(),
                            'connector_name' => $connector->getName() ?: 'Unnamed',
                        ]);
                    }
                    
                    try {
                        $this->entityManager->beginTransaction();
                        
                        $params = $connector->getConnectorParams();
                        $connector->setDateModified(new \DateTime());
                        $connector->setModifiedBy($this->getUser()->getId());
                        $name = trim((string) $connector->getName());

                        if ($this->entityManager->getRepository(Connector::class)->existsActiveName($name, $connector->getId())) {
                                $this->addFlash('connector.create.danger', $this->translator->trans('create_connector.duplicate_name'));
                                return $__debugReturn = $this->render('Connector/edit/fiche.html.twig', [
                                'connector' => $connector,
                                'form' => $form->createView(),
                                'connector_name' => $connector->getName() ?: 'Unnamed',
                            ]);
                        }
                        
                        $this->entityManager->persist($connector);
                        $this->entityManager->flush();
                        
                        $this->entityManager->commit();
                        
                        // Add success message
                        $this->addFlash('connector.edit.success', $this->translator->trans('edit_connector.saved_successfully'));
                        
                        // Redirect to detail view after successful edit
                        return $__debugReturn = $this->redirect($this->generateUrl('connector_detail', ['id' => $id]));
                        
                    } catch (Exception $e) {
                        $this->entityManager->rollback();
                        throw $e;
                    }
                } else {
                    // Form is not valid, collect and display errors
                    $errors = [];
                    foreach ($form->getErrors(true) as $error) {
                        $errors[] = $error->getMessage();
                    }
                    if (!empty($errors)) {
                        $request->getSession()->getFlashBag()->add('error', implode(', ', $errors));
                    }
                }
            } catch (Exception $e) {
                $this->logger->error('Connector save error: ' . $e->getMessage() . ' File: ' . $e->getFile() . ' Line: ' . $e->getLine());
                $request->getSession()->getFlashBag()->add('error', 'Error saving connector: ' . $e->getMessage());
            }
        }

        // Display the connector edit form
        return $__debugReturn = $this->render('Connector/edit/fiche.html.twig', [
            'connector' => $connector,
            'form' => $form->createView(),
            'connector_name' => $connector->getName(),
        ]);
    } finally {
            $this->debugLogger->logEnd(__CLASS__, __FUNCTION__, $__debugReturn);
        }
    }

    /**
     * Get connector data from database as JSON.
     * Used to populate form fields from database values.
     */
    #[Route('/api/connector/get-data/{id}', name: 'connector_get_data', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function getConnectorData($id): Response
    {
        $this->debugLogger->logStart(__CLASS__, __FUNCTION__, ['id' => $id]);
        $__debugReturn = null;
        try {
        try {
            // Load connector with proper permissions check
            $qb = $this->entityManager->getRepository(Connector::class)->createQueryBuilder('c');
            $qb->select('c', 'cp')->leftjoin('c.connectorParams', 'cp');

            if ($this->getUser()->isAdmin()) {
                $qb->where('c.id = :id AND c.deleted = 0')->setParameter('id', $id);
            } else {
                return $__debugReturn = $this->json(['success' => false, 'message' => 'User not admin'], 500);
            }

            $connector = $qb->getQuery()->getOneOrNullResult();

            if (!$connector) {
                return $__debugReturn = $this->json(['success' => false, 'message' => 'Connector not found'], 500);
            }

            // Initialize encrypter for decryption
            $encrypter = new Encrypter(substr($this->getParameter('secret'), -16));

            // Build response data
            $data = [
                'success' => true,
                'name' => $connector->getName(),
                'params' => []
            ];

            // Add connector parameters (decrypted)
            $data['decryptErrors'] = [];
            foreach ($connector->getConnectorParams() as $param) {
                $value = $param->getValue();
                // Try to decrypt the value
                if (!empty($value)) {
                    try {
                        $value = $encrypter->decrypt($value);
                    } catch (\Illuminate\Contracts\Encryption\DecryptException $e) {
                        // Encrypted with another secret (APP_SECRET changed): the user has to re-enter it
                        $value = '';
                        $data['decryptErrors'][] = $param->getName();
                    }
                }
                $data['params'][$param->getName()] = $value;
            }

            return $__debugReturn = $this->json($data);
        } catch (Exception $e) {
            $this->logger->error('Error fetching connector data: ' . $e->getMessage());
            return $__debugReturn = $this->json(['success' => false, 'message' => 'Error fetching connector data'], 500);
        }
    } finally {
            $this->debugLogger->logEnd(__CLASS__, __FUNCTION__, $__debugReturn);
        }
    }

    /* ******************************************************
     * METHODES PRATIQUES
     ****************************************************** */

    // Crée la pagination avec le Bundle Pagerfanta en fonction d'une requete
    private function nav_pagination($params, $orm = true)
    {
        $this->debugLogger->logStart(__CLASS__, __FUNCTION__, ['params' => $params, 'orm' => $orm]);
        $__debugReturn = null;
        try {
        /*
         * adapter_em_repository = requete
         * maxPerPage = integer
         * page = page en cours
         */

        if (is_array($params)) {
            $compact = [];
            //On passe l’adapter au bundle qui va s’occuper de la pagination
            if ($orm) {
                $queryBuilder = $params['adapter_em_repository'];
                $pagerfanta = new Pagerfanta(new QueryAdapter($queryBuilder));
                $compact['pager'] = $pagerfanta;
            } else {
                $compact['pager'] = new Pagerfanta(new ArrayAdapter($params['adapter_em_repository']));
            }

            //On définit le nombre d’article à afficher par page (que l’on a biensur définit dans le fichier param)
            $compact['pager']->setMaxPerPage($params['maxPerPage']);
            try {
                $compact['entities'] = $compact['pager']
                    //On indique au pager quelle page on veut
                    ->setCurrentPage($params['page'])
                    //On récupère les résultats correspondant
                    ->getCurrentPageResults();

                $compact['nb'] = $compact['pager']->getNbResults();
            } catch (NotValidCurrentPageException $e) {
                //Si jamais la page n’existe pas on léve une 404
                throw $this->createNotFoundException('Page not found. '.$e->getMessage());
            }

            return $__debugReturn = $compact;
        }

        return $__debugReturn = false;
    } finally {
            $this->debugLogger->logEnd(__CLASS__, __FUNCTION__, $__debugReturn);
        }
    }

    #[Route('/connector/{id}/detail', name: 'connector_detail')]
    public function detailAction(int $id, ConnectorService $connectorService)
    {
        $this->debugLogger->logStart(__CLASS__, __FUNCTION__, ['id' => $id]);
        $__debugReturn = null;
        try {
        // Same access rule as the edit page: admin, or the user who created the connector
        $connector = $connectorService->findAccessibleConnector($id, $this->getUser());

        if (!$connector) {
            throw $this->createNotFoundException('The connector does not exist');
        }

        $sensitiveFields = $connectorService->getSensitiveKeys($connector);

        $paramConnexion = [];
        $encrypter = new \Illuminate\Encryption\Encrypter(substr($this->getParameter('secret'), -16));
        foreach ($connector->getConnectorParams() as $param) {
            $key = $param->getName();
            $value = $param->getValue();
            // Secrets are never decrypted for display: the view only receives a mask
            if (in_array(strtolower($key), $sensitiveFields, true)) {
                $paramConnexion[$key] = (null === $value || '' === $value) ? $value : ConnectorService::SECRET_MASK;
                continue;
            }
            if (is_string($value)) {
                try {
                    $value = $encrypter->decrypt($value);
                } catch (\Exception $e) {
                }
            }
            $paramConnexion[$key] = $value;
        }

        return $__debugReturn = $this->render('Connector/detail/detail.html.twig', [
            'connector' => $connector,
            'paramConnexion' => $paramConnexion, 
            'sensitiveFields' => $sensitiveFields,
        ]);
    } finally {
            $this->debugLogger->logEnd(__CLASS__, __FUNCTION__, $__debugReturn);
        }
    }
}
