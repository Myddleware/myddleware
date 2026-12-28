<?php

namespace App\Form\Type;
use App\Entity\Document;
use App\Entity\Rule;
use App\Manager\FormulaManager;
use App\Repository\RuleRepository;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormInterface;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Validator\Constraints\Range;
use Symfony\Component\Validator\Constraints\Callback;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Validator\Context\ExecutionContextInterface;




class WorkflowType extends AbstractType
{
    public function __construct(private FormulaManager $formulaManager)
    {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $entityManager = $options['entityManager'];
        $entity = $options['entity']; // Access the entity passed to the form

        if ($entity !== null) {
            $existingCondition = $entity->getCondition();
            $existingRule = $entity->getRule();
        } else {
            $existingCondition = false;
            $existingRule = null;
        }

        $builder
            ->add('name', TextType::class, [
                'label' => 'view_edit_workflow.workflow_name',
                'required' => true,
                'attr' => [
                    'class' => 'form-control',
                    ],
            ]);
            $builder->add('description', TextareaType::class, [
                'label' => 'view_edit_workflow.Description',
                'attr' => [
                    'class' => 'form-control',
                    'rows' => 3  // This will make the textarea 3 rows tall
                ]
            ]);
            $builder->add('Rule', EntityType::class, [
                'label' => 'view_edit_workflow.Rule',
                'class' => Rule::class,
                'choices' => $options['entityManager']->getRepository(Rule::class)->findBy(['deleted' => 0]),
                'choice_label' => 'name',
                'choice_value' => 'id',
                'constraints' => [
                    new NotBlank(),
                ],
                'attr' => [
                    'class' => 'form-control',
                    ],
            ]);
            $builder->add('active', ChoiceType::class, [
                'label' => 'view_edit_workflow.Active',
                'choices' => [
                    'view_edit_workflow.Yes' => 1,
                    'view_edit_workflow.No' => 0,
                ],
                'attr' => [
                    'class' => 'form-control',
                ],
            ]);
            $builder->add('order', IntegerType::class, [
                'label' => 'view_edit_workflow.Order',
                'constraints' => [
                    new Range(
                        min: 0,
                        max: 50,
                        notInRangeMessage: 'You must enter a number between {{ min }} and {{ max }}.',
                    ),
                ],
                'attr' => [
                    'class' => 'form-control',
                    ],
                ]);
                $builder->add('condition', TextareaType::class, [
                    'label' => 'view_edit_workflow.Condition',
                    'data' => $existingCondition ?: '{status} == "', // Use existing condition if available, otherwise use default
                    'constraints' => [
                        new Callback(callback: function($payload, ExecutionContextInterface $context) use ($existingCondition, $existingRule, $entityManager) {
                                $payload = (string) $payload;
                                // Check for both possible patterns
                                if (strpos($payload, '{status} == "') === false && strpos($payload, '{status}=="') === false) {
                                    $context->buildViolation('The condition must contain either "{status} == " or "{status}==""')
                                        ->atPath('condition')
                                        ->addViolation();
                                }
                                // Check for the specific pattern indicating an empty condition
                                if (preg_match('/\(\{status\} == " ?\?"1":"0"\)/', $payload)) {
                                    $context->buildViolation('The condition is empty')
                                        ->atPath('condition')
                                        ->addViolation();
                                }
                                if (trim($payload) === '{status} == "' || trim($payload) === '{status}=="') {
                                    $context->buildViolation('The condition is incomplete. Please add a value to compare with.')
                                        ->atPath('condition')
                                        ->addViolation();

                                    return;
                                }
                                // Check the syntax, the functions and the fields, except if nothing has been modified
                                $form = $context->getRoot();
                                $rule = $form instanceof FormInterface && $form->has('Rule') ? $form->get('Rule')->getData() : null;
                                if (
                                    $rule !== $existingRule
                                    || preg_replace('/\s+/', '', $payload) !== preg_replace('/\s+/', '', (string) $existingCondition)
                                ) {
                                    // Without rule, the error is already displayed on the field Rule
                                    $availableFields = $rule instanceof Rule ? $this->getAvailableFields($rule, $entityManager) : null;
                                    $error = $this->formulaManager->getError($payload, false, $availableFields);
                                    if (null !== $error) {
                                        $context->buildViolation('{{ error }}')
                                            ->setParameter('{{ error }}', $error)
                                            ->addViolation();
                                    }
                                }
                            }),
                    ],
                    'attr' => [
                        'class' => 'form-control',
                        'rows' => 8,
                    ],
                ]);
            $builder->add('submit', SubmitType::class, [
                'label' => 'new_workflow_view.save',
                'attr' => [
                    'class' => 'mt-4  mb-4 btn btn-primary',
                    ],
            ])
        ;
    }

    /**
     * Fields given to the condition by DocumentManagerPremium::runWorkflow
     *
     * @return string[]
     */
    private function getAvailableFields(Rule $rule, EntityManagerInterface $entityManager): array
    {
        $fields = ['status', 'documentType', 'attempt', 'message', 'typeError'];
        foreach ($rule->getFields() as $ruleField) {
            foreach (explode(';', $ruleField->getSource()) as $sourceField) {
                if ('my_value' !== $sourceField) {
                    // The id of the record is saved with the name id in the document
                    $fields[] = 'source_'.('Myddleware_element_id' === $sourceField ? 'id' : $sourceField);
                }
            }
            $fields[] = 'target_'.$ruleField->getTarget();
        }
        // The history contains all the fields of the module when a record is deleted
        $fields[] = 'history_*';

        // Columns read by DocumentManager::setDocument
        $metadata = $entityManager->getClassMetadata(Document::class);
        $columns = array_merge($metadata->getColumnNames(), ['name_slug', 'mode', 'conn_id_source', 'conn_id_target', 'module_source']);
        foreach ($metadata->getAssociationNames() as $association) {
            if ($metadata->isAssociationWithSingleJoinColumn($association)) {
                $columns[] = $metadata->getSingleAssociationJoinColumnName($association);
            }
        }
        foreach ($columns as $column) {
            $fields[] = 'document_'.$column;
        }

        return array_values(array_unique($fields));
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => 'App\Entity\Workflow', // Replace with your actual Workflow entity class
            'entityManager' => null, // Allow the entityManager option
            'entity' => null, // Allow the entity option
        ]);
    }
}