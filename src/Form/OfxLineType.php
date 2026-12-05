<?php

declare(strict_types=1);

namespace App\Form;

use App\Dto\OfxLine;
use App\Enum\MarketEnum;
use App\Enum\OperationEnum;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\DateType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

final class OfxLineType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('decision', ChoiceType::class, [
                'label' => 'Decision',
                'choices' => [
                    'Approve' => 'approve',
                    'Skip' => 'skip',
                ],
                'expanded' => true,
                'multiple' => false,
                'placeholder' => false,
                'required' => true,
                'attr' => ['class' => 'ofx-decision'],
            ])
            ->add('movement', DateType::class, [
                'label' => 'Movement date',
                'widget' => 'single_text',
                'html5' => false,
                'format' => 'dd/MM/yyyy',
                'input' => 'datetime_immutable',
                'invalid_message' => 'Please enter the movement date as dd/mm/yyyy.',
                'attr' => [
                    'class' => 'form-input',
                    'data-controller' => 'date-picker',
                    'placeholder' => 'dd/mmm/yyyy',
                    'inputmode' => 'numeric',
                    'maxlength' => '10',
                ],
            ])
            ->add('liquidation', DateType::class, [
                'label' => 'Liquidation date',
                'widget' => 'single_text',
                'html5' => false,
                'format' => 'dd/MM/yyyy',
                'input' => 'datetime_immutable',
                'invalid_message' => 'Please enter the liquidation date as dd/mm/yyyy.',
                'attr' => [
                    'class' => 'form-input',
                    'data-controller' => 'date-picker',
                    'placeholder' => 'dd/mmm/yyyy',
                    'inputmode' => 'numeric',
                    'maxlength' => '10',
                ],
            ])
            ->add('operation', EnumType::class, [
                'class' => OperationEnum::class,
                'label' => 'Operation',
                'choice_label' => static fn (OperationEnum $case): string => $case->labels(),
                'placeholder' => 'Select…',
                'attr' => ['class' => 'form-input'],
            ])
            ->add('operationTypeName', ChoiceType::class, [
                'label' => 'Operation type',
                'choices' => $options['operation_types'],
                'placeholder' => 'Select…',
                'attr' => ['class' => 'form-input'],
            ])
            ->add('description', TextType::class, [
                'label' => 'Description',
                'attr' => [
                    'class' => 'form-input',
                    'placeholder' => 'e.g. Compra de PETR4',
                    'autocomplete' => 'off',
                ],
            ])
            ->add('totalPrice', NumberType::class, [
                'label' => 'Amount',
                'scale' => 2,
                'help' => 'Positive amount; debit/credit is chosen above.',
                'attr' => [
                    'class' => 'form-input',
                    'placeholder' => '0.00',
                    'step' => '0.01',
                    'inputmode' => 'decimal',
                ],
            ])
            ->add('tickerSymbol', ChoiceType::class, [
                'label' => 'Ticker',
                'choices' => $options['tickers'],
                'placeholder' => '— None —',
                'required' => false,
                'attr' => ['class' => 'form-input'],
            ])
            ->add('amount', IntegerType::class, [
                'label' => 'Quantity',
                'required' => false,
                'attr' => [
                    'class' => 'form-input',
                    'placeholder' => '0',
                    'inputmode' => 'numeric',
                ],
            ])
            ->add('unitPrice', NumberType::class, [
                'label' => 'Unit price',
                'scale' => 2,
                'required' => false,
                'attr' => [
                    'class' => 'form-input',
                    'placeholder' => '0.00',
                    'step' => '0.01',
                    'inputmode' => 'decimal',
                ],
            ])
            ->add('market', EnumType::class, [
                'class' => MarketEnum::class,
                'label' => 'Market',
                'choice_label' => static fn (MarketEnum $case): string => $case->labels(),
                'placeholder' => '— None —',
                'required' => false,
                'attr' => ['class' => 'form-input'],
            ])
            ->add('invoice', IntegerType::class, [
                'label' => 'Invoice / note',
                'required' => false,
                'attr' => [
                    'class' => 'form-input',
                    'placeholder' => '0',
                    'inputmode' => 'numeric',
                ],
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => OfxLine::class,
        ]);
        $resolver->setRequired(['operation_types', 'tickers']);
        $resolver->setAllowedTypes('operation_types', 'array');
        $resolver->setAllowedTypes('tickers', 'array');
    }
}
