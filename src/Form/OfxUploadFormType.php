<?php

declare(strict_types=1);

namespace App\Form;

use App\Dto\OfxUpload;
use App\Entity\Account;
use App\Entity\User;
use App\Repository\AccountRepository;
use SortDirection;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\File;
use Symfony\Component\Validator\Constraints\NotBlank;

final class OfxUploadFormType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $user = $options['user'];

        $builder
            ->add('account', EntityType::class, [
                'class' => Account::class,
                'label' => 'Account',
                'choice_label' => 'name',
                'placeholder' => 'Select…',
                'attr' => ['class' => 'form-input'],
                'query_builder' => static function (AccountRepository $repository) use ($user) {
                    $qb = $repository->createQueryBuilder('a')->orderBy('a.name', SortDirection::Ascending);
                    $qb->andWhere('a.user = :user')->setParameter('user', $user);

                    return $qb;
                },
                'constraints' => [new NotBlank(message: 'Please choose an account.')],
            ])
            ->add('operationTypeName', ChoiceType::class, [
                'label' => 'Default operation type',
                'choices' => $options['operation_types'],
                'placeholder' => 'Select…',
                'help' => 'Used when a description does not suggest Pix, Boleto, Débito, etc. Transferência is pre-selected when available; you can still change every row during review.',
                'attr' => ['class' => 'form-input'],
                'constraints' => [new NotBlank(message: 'Please choose a default operation type.')],
            ])
            ->add('file', FileType::class, [
                'label' => 'OFX file',
                'required' => true,
                'attr' => [
                    'class' => 'form-input',
                    'accept' => '.ofx,.qfx,.xml,text/xml,application/xml',
                ],
                'constraints' => [new File(
                    maxSize: '5M',
                    extensions: ['ofx', 'qfx', 'xml'],
                    mimeTypes: [
                        'text/xml',
                        'application/xml',
                        'text/plain',
                        'application/octet-stream',
                    ],
                    mimeTypesMessage: 'Please upload a valid OFX or XML file.',
                )],
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => OfxUpload::class,
        ]);
        $resolver->setRequired(['user', 'operation_types']);
        $resolver->setAllowedTypes('user', User::class);
        $resolver->setAllowedTypes('operation_types', 'array');
    }
}
