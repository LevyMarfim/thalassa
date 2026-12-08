<?php

declare(strict_types=1);

namespace App\Form;

use App\Dto\DatabaseDumpImport;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\File;
use Symfony\Component\Validator\Constraints\IsTrue;
use Symfony\Component\Validator\Constraints\NotBlank;

final class DatabaseDumpImportFormType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('file', FileType::class, [
                'label' => 'Database dump',
                'attr' => ['accept' => '.sql,application/sql,text/plain'],
                'constraints' => [
                    new NotBlank(message: 'Please choose a database dump.'),
                    new File(
                        maxSize: '64M',
                        // finfo reports a plain pg_dump as text/plain, not as
                        // application/sql, so the extension maps to both.
                        extensions: [
                            'sql' => ['application/sql', 'application/x-sql', 'text/x-sql', 'text/plain'],
                        ],
                        extensionsMessage: 'Please upload a SQL database dump.',
                        mimeTypesMessage: 'Please upload a SQL database dump.',
                    ),
                ],
            ])
            ->add('confirm', CheckboxType::class, [
                'label' => 'I understand that restoring this file replaces the entire database.',
                'constraints' => [
                    new IsTrue(message: 'Confirm that the restore replaces the entire database.'),
                ],
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => DatabaseDumpImport::class,
        ]);
    }
}
