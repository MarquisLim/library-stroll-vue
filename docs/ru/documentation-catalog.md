# Каталог документации проекта

Дата обзора: 24 октября 2026 года. Каталог фиксирует 89 исходных Markdown-файлов (557157 байт) до добавления отчёта в `docs/ru`.

Основной результат аудита: [Ollama, векторы и семантический поиск](ollama-semantic-search-audit.md).

## Последующие обновления

- **31.12.2026** — [руководство по архитектуре, функциям и эксплуатации](project-guide.md) и [отчёт об изменениях и проверке](2026-12-31-project-update.md). Актуальные планы собраны в [дорожной карте проекта](LibraryStroll_Roadmap.md) и [плане AI 5.x](ai-roadmap-v5.md).

- **02.11.2026** — [обновление проекта и инструкция по использованию](2026-11-02-project-update-and-usage.md): Laravel 13 / PHP 8.5, оформление сайта, студия, администрация, исправления доступа и мониторинг LLM/Qdrant. Используйте эту инструкцию для текущих требований к PHP и запуска обновления; перечень исходных материалов ниже сохранён как снимок аудита от 24.10.2026.

## Как читать материалы

`docs/ai` и `ai-service/README.md` описывают текущий AI-контур. `docs/assignment-1`–`docs/assignment-5` содержат учебные модели, проектные варианты, примеры и оценки; наличие компонента на диаграмме не доказывает его внедрение. `case-tool` и генератор DFD → UML — вспомогательные инструменты моделирования. Метаданные DSM в задании 4 описывают формы и таблицы, а AI-метаданные — содержание изображения; это разные механизмы.

## Полный перечень исходных файлов

| Файл | Тема из заголовка | Размер, байт |
| --- | --- | ---: |
| [ai-service/README.md](../../ai-service/README.md) | LibraryStroll AI Service | 1615 |
| [case-tool/INSTALL_GRAPHVIZ.md](../../case-tool/INSTALL_GRAPHVIZ.md) | Установка Graphviz для визуализации диаграмм | 3529 |
| [case-tool/INSTALL_PYTHON.md](../../case-tool/INSTALL_PYTHON.md) | Установка Python для CASE-инструмента | 3288 |
| [case-tool/README.md](../../case-tool/README.md) | CASE-инструмент для многоуровневого моделирования | 3627 |
| [docs/ai/api-contract.md](../../docs/ai/api-contract.md) | AI Service API Contract | 2637 |
| [docs/ai/architecture.md](../../docs/ai/architecture.md) | AI Architecture — LibraryStroll | 3596 |
| [docs/ai/evaluation-plan.md](../../docs/ai/evaluation-plan.md) | Evaluation Plan — Search Quality Benchmarking | 2109 |
| [docs/ai/metadata-schema.md](../../docs/ai/metadata-schema.md) | AI Metadata Schema | 2447 |
| [docs/ai/search-pipeline.md](../../docs/ai/search-pipeline.md) | Search Pipeline | 2110 |
| [docs/ai/windows-setup.md](../../docs/ai/windows-setup.md) | Windows Development Setup | 1868 |
| [docs/assignment-1/case-tool/description.md](../../docs/assignment-1/case-tool/description.md) | CASE-инструмент для многоуровневого моделирования | 4478 |
| [docs/assignment-1/case-tool/structure.md](../../docs/assignment-1/case-tool/structure.md) | Структура CASE-инструмента для многоуровневого моделирования | 4058 |
| [docs/assignment-1/diagrams/er-model.md](../../docs/assignment-1/diagrams/er-model.md) | Диаграмма 2: M1 - Концептуальная модель предметной области (ER-диаграмма) | 1999 |
| [docs/assignment-1/diagrams/hierarchy.md](../../docs/assignment-1/diagrams/hierarchy.md) | Диаграмма 1: Четырехуровневая иерархия моделей (M3-M0) | 5082 |
| [docs/assignment-1/m0-data-model/description.md](../../docs/assignment-1/m0-data-model/description.md) | M0: Модель данных (реализация) | 8181 |
| [docs/assignment-1/m1-conceptual/description.md](../../docs/assignment-1/m1-conceptual/description.md) | M1: Концептуальная модель предметной области | 13001 |
| [docs/assignment-1/m2-ontological/description.md](../../docs/assignment-1/m2-ontological/description.md) | M2: Онтологическая метамодель | 7426 |
| [docs/assignment-1/m3-linguistic/description.md](../../docs/assignment-1/m3-linguistic/description.md) | M3: Лингвистическая метамодель | 4366 |
| [docs/assignment-1/README.md](../../docs/assignment-1/README.md) | Задание 1. Проектирование многоуровневой модели предметной области с расширенной семантикой | 3262 |
| [docs/assignment-1/REPORT.md](../../docs/assignment-1/REPORT.md) | Отчет: Проектирование многоуровневой модели предметной области с расширенной семантикой | 8348 |
| [docs/assignment-1/report/INSTRUCTIONS.md](../../docs/assignment-1/report/INSTRUCTIONS.md) | Инструкция по выполнению задания по многоуровневому моделированию | 6407 |
| [docs/assignment-1/report/report-example.md](../../docs/assignment-1/report/report-example.md) | Отчет: Многоуровневое моделирование предметной области "Library Stroll" | 18483 |
| [docs/assignment-2/agile/activity-diagram.md](../../docs/assignment-2/agile/activity-diagram.md) | Диаграмма активностей - Agile модель | 3048 |
| [docs/assignment-2/agile/component-diagram.md](../../docs/assignment-2/agile/component-diagram.md) | Диаграмма компонентов - Agile модель | 2480 |
| [docs/assignment-2/agile/deployment-diagram.md](../../docs/assignment-2/agile/deployment-diagram.md) | Диаграмма развертывания - Agile модель | 3391 |
| [docs/assignment-2/agile/description.md](../../docs/assignment-2/agile/description.md) | Agile/Iterative модель для Library Stroll | 10916 |
| [docs/assignment-2/comparison/comparison-table.md](../../docs/assignment-2/comparison/comparison-table.md) | Таблица сравнения моделей жизненного цикла | 7942 |
| [docs/assignment-2/comparison/conclusion.md](../../docs/assignment-2/comparison/conclusion.md) | Обоснованный выбор оптимальной модели для Library Stroll | 8103 |
| [docs/assignment-2/comparison/metrics.md](../../docs/assignment-2/comparison/metrics.md) | Метрики риска, стоимости и гибкости | 8558 |
| [docs/assignment-2/comparison/simulation.md](../../docs/assignment-2/comparison/simulation.md) | Имитационное моделирование изменений требований | 9475 |
| [docs/assignment-2/README.md](../../docs/assignment-2/README.md) | Задание 2: Сравнительное моделирование архитектуры ИС в разных жизненных циклах | 8705 |
| [docs/assignment-2/REPORT_SHORT.md](../../docs/assignment-2/REPORT_SHORT.md) | Отчет: Сравнительное моделирование архитектуры ИС в разных жизненных циклах | 26975 |
| [docs/assignment-2/REPORT.md](../../docs/assignment-2/REPORT.md) | Отчет: Сравнительное моделирование архитектуры ИС в разных жизненных циклах | 66857 |
| [docs/assignment-2/spiral/activity-diagram.md](../../docs/assignment-2/spiral/activity-diagram.md) | Диаграмма активностей - Spiral модель | 3109 |
| [docs/assignment-2/spiral/component-diagram.md](../../docs/assignment-2/spiral/component-diagram.md) | Диаграмма компонентов - Spiral модель | 3336 |
| [docs/assignment-2/spiral/deployment-diagram.md](../../docs/assignment-2/spiral/deployment-diagram.md) | Диаграмма развертывания - Spiral модель | 2824 |
| [docs/assignment-2/spiral/description.md](../../docs/assignment-2/spiral/description.md) | Спиральная модель (Spiral) для Library Stroll | 9764 |
| [docs/assignment-2/waterfall/activity-diagram.md](../../docs/assignment-2/waterfall/activity-diagram.md) | Диаграмма активностей - Waterfall модель | 2913 |
| [docs/assignment-2/waterfall/component-diagram.md](../../docs/assignment-2/waterfall/component-diagram.md) | Диаграмма компонентов - Waterfall модель | 4192 |
| [docs/assignment-2/waterfall/deployment-diagram.md](../../docs/assignment-2/waterfall/deployment-diagram.md) | Диаграмма развертывания - Waterfall модель | 4466 |
| [docs/assignment-2/waterfall/description.md](../../docs/assignment-2/waterfall/description.md) | Каскадная модель (Waterfall) для Library Stroll | 7086 |
| [docs/assignment-3/analysis/comparison.md](../../docs/assignment-3/analysis/comparison.md) | Сравнение до и после трансформации | 7079 |
| [docs/assignment-3/analysis/principles-analysis.md](../../docs/assignment-3/analysis/principles-analysis.md) | Анализ принципов трансляции DFD → UML | 8285 |
| [docs/assignment-3/dfd/level-0.md](../../docs/assignment-3/dfd/level-0.md) | DFD Уровень 0 - Контекстная диаграмма | 2022 |
| [docs/assignment-3/dfd/level-1.md](../../docs/assignment-3/dfd/level-1.md) | DFD Уровень 1 - Декомпозиция системы | 3091 |
| [docs/assignment-3/dfd/level-2.md](../../docs/assignment-3/dfd/level-2.md) | DFD Уровень 2 - Элементарные процессы | 4022 |
| [docs/assignment-3/generator/examples/README.md](../../docs/assignment-3/generator/examples/README.md) | Примеры использования генератора DFD → UML | 3308 |
| [docs/assignment-3/generator/EXPLANATION.md](../../docs/assignment-3/generator/EXPLANATION.md) | Объяснение работы генератора dfd-to-uml.py | 10275 |
| [docs/assignment-3/generator/HOW_TO_USE.md](../../docs/assignment-3/generator/HOW_TO_USE.md) | Как использовать генератор DFD → UML | 4037 |
| [docs/assignment-3/generator/README.md](../../docs/assignment-3/generator/README.md) | Генератор UML из DFD | 3222 |
| [docs/assignment-3/README.md](../../docs/assignment-3/README.md) | Задание 3. Разработка интегрированной системы структурного и объектного моделирования | 4524 |
| [docs/assignment-3/REPORT.md](../../docs/assignment-3/REPORT.md) | Отчет: Разработка интегрированной системы структурного и объектного моделирования | 15734 |
| [docs/assignment-3/sadt/a0-diagram.md](../../docs/assignment-3/sadt/a0-diagram.md) | SADT Диаграмма A0 - Верхний уровень | 2859 |
| [docs/assignment-3/sadt/a1-diagrams.md](../../docs/assignment-3/sadt/a1-diagrams.md) | SADT Диаграммы A1 - Декомпозиция A0 | 3629 |
| [docs/assignment-3/translation/mapping-table.md](../../docs/assignment-3/translation/mapping-table.md) | Таблица сопоставления элементов DFD и UML | 5626 |
| [docs/assignment-3/translation/translation-rules.md](../../docs/assignment-3/translation/translation-rules.md) | Правила трансляции DFD → UML | 6214 |
| [docs/assignment-3/uml/activity-diagrams.md](../../docs/assignment-3/uml/activity-diagrams.md) | UML Диаграммы активностей | 3724 |
| [docs/assignment-3/uml/class-diagram.md](../../docs/assignment-3/uml/class-diagram.md) | UML Диаграмма классов | 3744 |
| [docs/assignment-3/uml/sequence-diagrams.md](../../docs/assignment-3/uml/sequence-diagrams.md) | UML Диаграммы последовательности | 3602 |
| [docs/assignment-4/experiment/after.md](../../docs/assignment-4/experiment/after.md) | Состояние системы ПОСЛЕ изменения метамодели | 4639 |
| [docs/assignment-4/experiment/before.md](../../docs/assignment-4/experiment/before.md) | Состояние системы ДО изменения метамодели | 1967 |
| [docs/assignment-4/experiment/README.md](../../docs/assignment-4/experiment/README.md) | Эксперимент: Изменение метамодели без перекомпиляции | 1370 |
| [docs/assignment-4/interpreter/README.md](../../docs/assignment-4/interpreter/README.md) | Интерпретатор метамодели | 5851 |
| [docs/assignment-4/metamodel/ontology.md](../../docs/assignment-4/metamodel/ontology.md) | Онтологическая метамодель системы управления метаданными | 8372 |
| [docs/assignment-4/prototype/README.md](../../docs/assignment-4/prototype/README.md) | Прототип системы управления метаданными | 3903 |
| [docs/assignment-4/README.md](../../docs/assignment-4/README.md) | Задание 4. Создание системы с управлением метаданными (DSM-подход) | 4163 |
| [docs/assignment-4/REPORT.md](../../docs/assignment-4/REPORT.md) | Отчет: Создание системы с управлением метаданными (DSM-подход) | 13584 |
| [docs/assignment-4/uml-diagrams/activity-diagram.md](../../docs/assignment-4/uml-diagrams/activity-diagram.md) | UML Диаграмма активности - Процесс интерпретации метаданных | 4730 |
| [docs/assignment-4/uml-diagrams/class-diagram.md](../../docs/assignment-4/uml-diagrams/class-diagram.md) | UML Диаграмма классов - Метамодель системы | 7127 |
| [docs/assignment-4/uml-diagrams/component-diagram.md](../../docs/assignment-4/uml-diagrams/component-diagram.md) | UML Диаграмма компонентов - Система управления метаданными | 5677 |
| [docs/assignment-5/architecture/design.md](../../docs/assignment-5/architecture/design.md) | Архитектура приложения с применением GRASP шаблонов | 4561 |
| [docs/assignment-5/evaluation/consistency.md](../../docs/assignment-5/evaluation/consistency.md) | Оценка согласованности между UML-моделями | 7286 |
| [docs/assignment-5/evaluation/reusability.md](../../docs/assignment-5/evaluation/reusability.md) | Оценка повторного использования компонентов | 4772 |
| [docs/assignment-5/evaluation/solid.md](../../docs/assignment-5/evaluation/solid.md) | Оценка соответствия принципам SOLID | 7347 |
| [docs/assignment-5/evaluation/stability.md](../../docs/assignment-5/evaluation/stability.md) | Оценка устойчивости к изменениям | 4466 |
| [docs/assignment-5/grasp-patterns/patterns.md](../../docs/assignment-5/grasp-patterns/patterns.md) | GRASP шаблоны проектирования | 8686 |
| [docs/assignment-5/README.md](../../docs/assignment-5/README.md) | Задание 5. Комплексное проектирование с применением UML и шаблонов GRASP | 3217 |
| [docs/assignment-5/REPORT.md](../../docs/assignment-5/REPORT.md) | Отчет: Комплексное проектирование с применением UML и шаблонов GRASP | 13902 |
| [docs/assignment-5/uml-diagrams/activity/comment-process-activity.md](../../docs/assignment-5/uml-diagrams/activity/comment-process-activity.md) | Activity диаграмма - Процесс комментирования | 3743 |
| [docs/assignment-5/uml-diagrams/activity/upload-artwork-activity.md](../../docs/assignment-5/uml-diagrams/activity/upload-artwork-activity.md) | Activity диаграмма - Загрузка работы | 3426 |
| [docs/assignment-5/uml-diagrams/class/class-diagram.md](../../docs/assignment-5/uml-diagrams/class/class-diagram.md) | Class диаграмма - Логическая структура системы | 6129 |
| [docs/assignment-5/uml-diagrams/component/component-diagram.md](../../docs/assignment-5/uml-diagrams/component/component-diagram.md) | Component диаграмма - Архитектура реализации | 4268 |
| [docs/assignment-5/uml-diagrams/deployment/deployment-diagram.md](../../docs/assignment-5/uml-diagrams/deployment/deployment-diagram.md) | Deployment диаграмма - Развертывание системы | 4452 |
| [docs/assignment-5/uml-diagrams/sequence/comment-sequence.md](../../docs/assignment-5/uml-diagrams/sequence/comment-sequence.md) | Sequence диаграмма - Добавление комментария | 4616 |
| [docs/assignment-5/uml-diagrams/sequence/upload-artwork-sequence.md](../../docs/assignment-5/uml-diagrams/sequence/upload-artwork-sequence.md) | Sequence диаграмма - Загрузка работы | 3804 |
| [docs/assignment-5/uml-diagrams/use-case/use-case-diagram.md](../../docs/assignment-5/uml-diagrams/use-case/use-case-diagram.md) | Use Case диаграмма - Library Stroll | 5764 |
| [README.md](../../README.md) | About Laravel | 4109 |
| [resources/markdown/policy.md](../../resources/markdown/policy.md) | Privacy Policy | 84 |
| [resources/markdown/terms.md](../../resources/markdown/terms.md) | Terms of Service | 88 |

## Основные расхождения с работающим приложением

- Корневой README — шаблон Laravel: он не объясняет запуск LibraryStroll и AI.
- В assignment-2 и assignment-5 показаны кластеры, Redis, Elasticsearch, Vue Router и другие проектные варианты. В текущем поисковом коде работают SQL `LIKE`, HTTP-клиент Python и RRF; Elasticsearch и отдельный Vue Router по зависимостям и маршрутам не подключены.
- `docs/assignment-4/prototype/README.md` описывает `/api/meta/*`, `DynamicForm` и `DynamicTable`; соответствующих действующих маршрутов и Vue-компонентов в основном приложении не обнаружено. Прототип не следует разворачивать поверх рабочей базы по его примеру `.env`.
- В assignment-5 есть Python-примеры сервисов и упоминание React Native. В основном приложении используются Laravel/PHP, Vue/Inertia и Capacitor; примеры из задания не являются действующим AI-сервисом.
- Команда `ai:evaluate` из `docs/ai/evaluation-plan.md` отсутствует в Artisan. Это план оценки качества, а не готовый измерительный инструмент.
- В Windows-инструкции `queue:work --queue=ai --timeout=300` не согласован с `retry_after=240`. Нужен больший интервал повторной выдачи задания.
- В API rerank есть только возврат исходного порядка; включение PHP-флага не добавляет модель переранжирования.
- `resources/markdown/policy.md` и `terms.md` — короткие шаблоны. Отдельные публичные юридические Vue-страницы следует рассматривать независимо.
- В старых инструкциях встречаются пути `C:\OSPanel\domains\...` и ссылки на перенесённые или отсутствующие файлы (`docs/metamodeling-plan.md`, `docs/report-example.md`, `experiment/demo.md`). Актуальный проверенный корень — `B:\projects\library-stroll-vue`.

Рекомендация: сохранить учебные материалы как архив проектирования, добавить в корневой README ссылки на фактическую архитектуру, процедуры запуска и этот аудит; примеры и запланированные возможности явно пометить.

После аудита добавлена [практическая инструкция импорта артов](data-import.md), а в корневом README появились команды подготовки базы и музейного импорта. Список выше остаётся снимком исходных 89 документов на момент аудита.
