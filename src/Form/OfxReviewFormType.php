<?php

declare(strict_types=1);

namespace App\Form;

use App\Dto\OfxDraft;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CollectionType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

final class OfxReviewFormType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('lines', CollectionType::class, [
            'entry_type' => OfxLineType::class,
            'entry_options' => [
                'operation_types' => $options['operation_types'],
                'tickers' => $options['tickers'],
            ],
            'label' => false,
            'allow_add' => false,
            'allow_delete' => false,
        ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => OfxDraft::class,
        ]);
        $resolver->setRequired(['operation_types', 'tickers']);
        $resolver->setAllowedTypes('operation_types', 'array');
        $resolver->setAllowedTypes('tickers', 'array');
    }
}
